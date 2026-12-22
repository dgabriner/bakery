<?php
/**
 * Product catalog photo uploads for managers.
 */
if (!defined('ACCESS_ALLOWED')) {
    die('Direct access not permitted');
}

class ProductPhotoHandler {
    private $uploadDir;
    private $uploadUrl;
    private $maxSize;
    private $allowedTypes;

    public function __construct($uploadDir = null, $uploadUrl = null) {
        $this->uploadDir = $uploadDir !== null
            ? rtrim(str_replace('\\', '/', (string)$uploadDir), '/') . '/'
            : dirname(__FILE__) . '/../uploads/product_photos/';
        $this->uploadUrl = $uploadUrl !== null
            ? (string)$uploadUrl
            : (defined('BASE_URL') ? BASE_URL : '/') . 'uploads/product_photos/';
        $this->maxSize = 10 * 1024 * 1024;
        $this->allowedTypes = ['image/jpeg', 'image/jpg', 'image/png', 'image/webp', 'image/gif', 'image/heic', 'image/heif'];
        $this->ensureDirectoriesExist();
    }

    public function uploadDir() {
        return $this->uploadDir;
    }

    public function processUpload(PDO $db, $file, $productId, $setPrimary = true) {
        $productId = (int)$productId;
        if ($productId <= 0) {
            return ['success' => false, 'error' => 'Invalid product'];
        }

        $validation = $this->validateFile($file);
        if (!$validation['valid']) {
            return ['success' => false, 'error' => $validation['error']];
        }

        $filename = $this->generateFilename($file['name'], $productId);
        $yearMonth = date('Y/m');
        $targetDir = $this->uploadDir . $yearMonth . '/';

        if (!is_dir($targetDir) && !@mkdir($targetDir, 0755, true)) {
            return ['success' => false, 'error' => 'Failed to create upload directory'];
        }

        $pixelCheck = $this->rejectOversizedPixels($file['tmp_name']);
        if ($pixelCheck !== null) {
            return ['success' => false, 'error' => $pixelCheck];
        }

        $targetPath = $targetDir . $filename;
        if (!$this->storeIncomingFile($file['tmp_name'], $targetPath)) {
            return ['success' => false, 'error' => 'Failed to save uploaded file'];
        }

        $pixelCheck = $this->rejectOversizedPixels($targetPath);
        if ($pixelCheck !== null) {
            @unlink($targetPath);
            return ['success' => false, 'error' => $pixelCheck];
        }

        $processed = $this->writeCatalogSizes($targetPath);
        if (empty($processed['ok'])) {
            @unlink($targetPath);
            @unlink(bakery_product_photo_small_full_path($targetPath));
            return ['success' => false, 'error' => $processed['error'] ?? 'Could not process photo'];
        }

        $finalSize = @filesize($targetPath);
        if ($finalSize === false) {
            $finalSize = $file['size'];
        }

        $relativePath = $yearMonth . '/' . $filename;
        $smallRelative = bakery_product_photo_small_relative($relativePath);

        try {
            $db->beginTransaction();

            if ($setPrimary) {
                $clear = $db->prepare('UPDATE product_images SET is_primary = 0 WHERE product_id = ?');
                $clear->execute([$productId]);
            }

            $sortStmt = $db->prepare('SELECT COALESCE(MAX(sort_order), 0) + 1 FROM product_images WHERE product_id = ?');
            $sortStmt->execute([$productId]);
            $sortOrder = (int)$sortStmt->fetchColumn();

            $isPrimary = $setPrimary ? 1 : 0;
            if (!$setPrimary) {
                $hasPrimary = $db->prepare('SELECT 1 FROM product_images WHERE product_id = ? AND is_primary = 1 LIMIT 1');
                $hasPrimary->execute([$productId]);
                if (!$hasPrimary->fetchColumn()) {
                    $isPrimary = 1;
                }
            }

            $ins = $db->prepare(
                'INSERT INTO product_images (product_id, filename, file_path, is_primary, sort_order, file_size, mime_type)
                 VALUES (?, ?, ?, ?, ?, ?, ?)'
            );
            $ins->execute([
                $productId,
                $filename,
                $relativePath,
                $isPrimary,
                $sortOrder,
                $finalSize,
                'image/jpeg',
            ]);

            $imageId = (int)$db->lastInsertId();
            $db->commit();

            return [
                'success' => true,
                'data' => [
                    'id' => $imageId,
                    'filename' => $filename,
                    'file_path' => $relativePath,
                    'small_path' => $smallRelative,
                    'url' => $this->uploadUrl . $relativePath,
                    'small_url' => $this->uploadUrl . $smallRelative,
                    'is_primary' => (bool)$isPrimary,
                ],
            ];
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            @unlink($targetPath);
            @unlink($this->uploadDir . $smallRelative);
            error_log('Product photo DB error: ' . $e->getMessage());
            return ['success' => false, 'error' => 'Failed to save photo record'];
        }
    }

    public function setPrimary(PDO $db, $productId, $imageId) {
        $productId = (int)$productId;
        $imageId = (int)$imageId;
        $check = $db->prepare('SELECT id FROM product_images WHERE id = ? AND product_id = ? LIMIT 1');
        $check->execute([$imageId, $productId]);
        if (!$check->fetchColumn()) {
            return ['success' => false, 'error' => 'Image not found'];
        }

        $db->beginTransaction();
        $db->prepare('UPDATE product_images SET is_primary = 0 WHERE product_id = ?')->execute([$productId]);
        $db->prepare('UPDATE product_images SET is_primary = 1 WHERE id = ?')->execute([$imageId]);
        $db->commit();

        return ['success' => true];
    }

    public function deleteImage(PDO $db, $productId, $imageId) {
        $productId = (int)$productId;
        $imageId = (int)$imageId;
        $stmt = $db->prepare('SELECT * FROM product_images WHERE id = ? AND product_id = ? LIMIT 1');
        $stmt->execute([$imageId, $productId]);
        $row = $stmt->fetch();
        if (!$row) {
            return ['success' => false, 'error' => 'Image not found'];
        }

        $relativePath = ltrim(str_replace('\\', '/', (string)$row['file_path']), '/');
        $wasPrimary = (int)$row['is_primary'] === 1;
        $db->prepare('DELETE FROM product_images WHERE id = ?')->execute([$imageId]);

        $stillUsed = $db->prepare('SELECT 1 FROM product_images WHERE file_path = ? LIMIT 1');
        $stillUsed->execute([$relativePath]);
        if (!$stillUsed->fetchColumn()) {
            $this->unlinkOwnedFile($relativePath);
            $smallRelative = bakery_product_photo_small_relative($relativePath);
            if ($smallRelative !== '' && $smallRelative !== $relativePath) {
                $smallUsed = $db->prepare('SELECT 1 FROM product_images WHERE file_path = ? LIMIT 1');
                $smallUsed->execute([$smallRelative]);
                if (!$smallUsed->fetchColumn()) {
                    $this->unlinkOwnedFile($smallRelative);
                }
            }
        }

        if ($wasPrimary) {
            $next = $db->prepare(
                'SELECT id FROM product_images WHERE product_id = ? ORDER BY sort_order, id LIMIT 1'
            );
            $next->execute([$productId]);
            $nextId = $next->fetchColumn();
            if ($nextId) {
                $db->prepare('UPDATE product_images SET is_primary = 1 WHERE id = ?')->execute([(int)$nextId]);
            }
        }

        return ['success' => true];
    }

    public function listImages(PDO $db, $productId) {
        $stmt = $db->prepare(
            'SELECT id, filename, file_path, is_primary, sort_order, created_at
             FROM product_images WHERE product_id = ? ORDER BY is_primary DESC, sort_order, id'
        );
        $stmt->execute([(int)$productId]);
        $rows = $stmt->fetchAll();
        foreach ($rows as &$row) {
            $relative = ltrim((string)$row['file_path'], '/');
            $display = bakery_product_photo_display_relative($relative, $this->uploadDir, true);
            $row['url'] = $this->uploadUrl . $display;
            $row['full_url'] = $this->uploadUrl . $relative;
            $row['is_primary'] = (int)$row['is_primary'] === 1;
        }
        return $rows;
    }

    /**
     * Orderable products whose primary photo is missing, a -generic file, or a known duplicate.
     *
     * @return array{need:int,total:int,products:list<array<string,mixed>>}
     */
    public function needsRealPhotoReport(PDO $db) {
        return bakery_product_photo_needs_real_report($db, $this->uploadDir, $this->uploadUrl);
    }

    private function ensureDirectoriesExist() {
        if (!is_dir($this->uploadDir)) {
            @mkdir($this->uploadDir, 0755, true);
        }
    }

    private function storeIncomingFile($tmpName, $targetPath) {
        if (is_uploaded_file($tmpName)) {
            return move_uploaded_file($tmpName, $targetPath);
        }
        if (PHP_SAPI === 'cli' && is_file($tmpName)) {
            return copy($tmpName, $targetPath);
        }
        return false;
    }

    private function unlinkOwnedFile($relativePath) {
        $relativePath = ltrim(str_replace('\\', '/', (string)$relativePath), '/');
        if ($relativePath === '' || strpos($relativePath, '..') !== false) {
            return;
        }
        $fullPath = $this->uploadDir . $relativePath;
        $realRoot = realpath($this->uploadDir);
        $realFile = realpath($fullPath);
        if ($realRoot === false || $realFile === false) {
            return;
        }
        if ($relativePath === 'catalog' || strpos($relativePath, 'catalog/') === 0) {
            return;
        }
        $rootPrefix = $realRoot . DIRECTORY_SEPARATOR;
        if (strpos($realFile, $rootPrefix) !== 0) {
            return;
        }
        if (is_file($realFile)) {
            @unlink($realFile);
        }
    }

    /**
     * @return string|null error text when the image is over the pixel cap
     */
    private function rejectOversizedPixels($path) {
        $info = @getimagesize($path);
        if (!$info) {
            // No size means no pixel cap, so refuse before any decode.
            return 'Could not read photo';
        }
        $pixels = (int)$info[0] * (int)$info[1];
        if ($pixels > 40000000) {
            return 'Photo is too large';
        }
        return null;
    }

    private function validateFile($file) {
        if ($file['error'] !== UPLOAD_ERR_OK) {
            return ['valid' => false, 'error' => 'Upload failed'];
        }
        if ($file['size'] > $this->maxSize) {
            return ['valid' => false, 'error' => 'File too large (max 10 MB)'];
        }

        $detectedMimeType = $file['type'];
        if (function_exists('finfo_open')) {
            $finfo = finfo_open(FILEINFO_MIME_TYPE);
            $detected = finfo_file($finfo, $file['tmp_name']);
            finfo_close($finfo);
            if ($detected && $detected !== 'application/octet-stream') {
                $detectedMimeType = $detected;
            }
        }

        if (!in_array($detectedMimeType, $this->allowedTypes, true)) {
            return ['valid' => false, 'error' => 'Invalid file type'];
        }

        return ['valid' => true];
    }

    private function generateFilename($originalName, $productId) {
        // Always store JPEG. This folder is served publicly, so a client
        // name like photo.php must never survive into the stored file name.
        $timestamp = date('Ymd_His');
        $unique = substr(md5(uniqid((string)rand(), true)), 0, 8);
        return "product{$productId}_{$timestamp}_{$unique}.jpg";
    }

    /**
     * Square-crop, write a 1200 px JPEG at quality 85, and a 400 px JPEG beside it.
     * Re-encoding drops EXIF, including location.
     *
     * @return array{ok:bool,error?:string}
     */
    private function writeCatalogSizes($imagePath) {
        $pixelCheck = $this->rejectOversizedPixels($imagePath);
        if ($pixelCheck !== null) {
            return ['ok' => false, 'error' => $pixelCheck];
        }
        $source = bakery_product_photo_load_gd($imagePath);
        if (!$source) {
            return ['ok' => false, 'error' => 'Could not read photo'];
        }
        if ((imagesx($source) * imagesy($source)) > 40000000) {
            imagedestroy($source);
            return ['ok' => false, 'error' => 'Photo is too large'];
        }

        $square = bakery_product_photo_center_square($source);
        imagedestroy($source);
        if (!$square) {
            return ['ok' => false, 'error' => 'Could not crop photo'];
        }

        $main = bakery_product_photo_fit_square($square, 1200);
        $small = bakery_product_photo_fit_square($square, 400);
        imagedestroy($square);
        if (!$main || !$small) {
            if ($main) {
                imagedestroy($main);
            }
            if ($small) {
                imagedestroy($small);
            }
            return ['ok' => false, 'error' => 'Could not resize photo'];
        }

        $wroteMain = imagejpeg($main, $imagePath, 85);
        $smallPath = bakery_product_photo_small_full_path($imagePath);
        $wroteSmall = imagejpeg($small, $smallPath, 85);
        imagedestroy($main);
        imagedestroy($small);

        if (!$wroteMain || !$wroteSmall || !is_file($imagePath) || !is_file($smallPath)) {
            @unlink($smallPath);
            return ['ok' => false, 'error' => 'Could not save photo sizes'];
        }

        return ['ok' => true];
    }
}

function bakery_product_photo_root() {
    return dirname(__FILE__) . '/../uploads/product_photos/';
}

function bakery_product_photo_is_small_name($path) {
    return (bool)preg_match('/_400\.jpe?g$/i', (string)$path);
}

function bakery_product_photo_small_relative($relativePath) {
    $relativePath = ltrim(str_replace('\\', '/', (string)$relativePath), '/');
    if ($relativePath === '' || bakery_product_photo_is_small_name($relativePath)) {
        return $relativePath;
    }
    $dot = strrpos($relativePath, '.');
    if ($dot === false) {
        return $relativePath . '_400.jpg';
    }
    return substr($relativePath, 0, $dot) . '_400.jpg';
}

function bakery_product_photo_small_full_path($fullPath) {
    $fullPath = str_replace('\\', '/', (string)$fullPath);
    $dot = strrpos($fullPath, '.');
    if ($dot === false) {
        return $fullPath . '_400.jpg';
    }
    return substr($fullPath, 0, $dot) . '_400.jpg';
}

function bakery_product_photo_display_relative($relativePath, $uploadDir, $preferSmall = true) {
    $relativePath = ltrim(str_replace('\\', '/', (string)$relativePath), '/');
    if ($preferSmall) {
        $small = bakery_product_photo_small_relative($relativePath);
        $root = rtrim(str_replace('\\', '/', (string)$uploadDir), '/') . '/';
        if ($small !== '' && is_file($root . $small)) {
            return $small;
        }
    }
    return $relativePath;
}

function bakery_product_photo_is_generic_path($relativePath) {
    $base = strtolower(basename(str_replace('\\', '/', (string)$relativePath)));
    return strpos($base, '-generic.') !== false;
}

/**
 * @return array<string, string> relative path => sha256
 */
function bakery_product_photo_hash_tree($uploadDir) {
    $hashes = [];
    foreach (bakery_product_photo_image_files($uploadDir) as $relative => $full) {
        $hash = @hash_file('sha256', $full);
        if ($hash) {
            $hashes[$relative] = $hash;
        }
    }
    return $hashes;
}

/**
 * Hashes only the files that share a byte size with another file. Files of
 * different sizes cannot be copies, so the page skips hashing almost every
 * photo on each visit. The dedupe script still uses the full tree.
 *
 * @return array<string, string> relative path => sha256
 */
function bakery_product_photo_duplicate_candidate_hashes($uploadDir) {
    $bySize = [];
    foreach (bakery_product_photo_image_files($uploadDir) as $relative => $full) {
        $size = @filesize($full);
        if ($size === false) {
            continue;
        }
        $bySize[$size][$relative] = $full;
    }
    $hashes = [];
    foreach ($bySize as $files) {
        if (count($files) < 2) {
            continue;
        }
        foreach ($files as $relative => $full) {
            $hash = @hash_file('sha256', $full);
            if ($hash) {
                $hashes[$relative] = $hash;
            }
        }
    }
    return $hashes;
}

/**
 * @return array<string, string> relative path => full path, image files only
 */
function bakery_product_photo_image_files($uploadDir) {
    $root = rtrim(str_replace('\\', '/', (string)$uploadDir), '/');
    $files = [];
    if (!is_dir($root)) {
        return $files;
    }
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)
    );
    foreach ($iterator as $file) {
        if (!$file->isFile()) {
            continue;
        }
        $full = str_replace('\\', '/', $file->getPathname());
        $relative = ltrim(substr($full, strlen($root)), '/');
        if ($relative === '' || strpos($relative, '..') !== false) {
            continue;
        }
        $ext = strtolower(pathinfo($relative, PATHINFO_EXTENSION));
        if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'gif'], true)) {
            continue;
        }
        $files[$relative] = $full;
    }
    return $files;
}

/**
 * @param array<string, string> $hashes
 * @return array<string, list<string>> hash => relative paths (small copies omitted)
 */
function bakery_product_photo_hash_groups(array $hashes) {
    $groups = [];
    foreach ($hashes as $relative => $hash) {
        if (bakery_product_photo_is_small_name($relative)) {
            continue;
        }
        $groups[$hash][] = $relative;
    }
    return $groups;
}

function bakery_product_photo_canonical_catalog_path(array $paths) {
    $catalog = [];
    $preferred = [];
    foreach ($paths as $path) {
        $normalized = ltrim(str_replace('\\', '/', (string)$path), '/');
        if (strpos($normalized, 'catalog/') === 0 && !bakery_product_photo_is_small_name($normalized)) {
            $catalog[] = $normalized;
            if (!bakery_product_photo_is_generic_path($normalized)) {
                $preferred[] = $normalized;
            }
        }
    }
    $pick = $preferred ?: $catalog;
    if (!$pick) {
        return null;
    }
    sort($pick, SORT_STRING);
    return $pick[0];
}

/**
 * @return array{need:int,total:int,products:list<array<string,mixed>>}
 */
function bakery_product_photo_needs_real_report(PDO $db, $uploadDir = null, $uploadUrl = null) {
    $uploadDir = $uploadDir !== null ? $uploadDir : bakery_product_photo_root();
    $uploadUrl = $uploadUrl !== null
        ? $uploadUrl
        : ((defined('BASE_URL') ? BASE_URL : '/') . 'uploads/product_photos/');

    $empty = ['need' => 0, 'total' => 0, 'products' => []];
    if (!function_exists('table_exists') || !table_exists($db, 'product_images')) {
        return $empty;
    }

    $rows = $db->query(
        "SELECT p.id, p.name, pl.name AS product_line_name,
                thumb.file_path AS thumb_path
         FROM products p
         JOIN dough_types dt ON dt.id = p.dough_type_id
         JOIN product_lines pl ON pl.id = dt.product_line_id
         LEFT JOIN product_images thumb ON thumb.id = (
             SELECT pi.id FROM product_images pi
             WHERE pi.product_id = p.id
             ORDER BY pi.is_primary DESC, pi.sort_order, pi.id
             LIMIT 1
         )
         WHERE pl.name <> 'Retail'
         ORDER BY p.name"
    )->fetchAll(PDO::FETCH_ASSOC);

    $hashes = bakery_product_photo_duplicate_candidate_hashes($uploadDir);
    $groups = bakery_product_photo_hash_groups($hashes);
    $duplicateHashes = [];
    foreach ($groups as $hash => $paths) {
        if (count($paths) > 1) {
            $duplicateHashes[$hash] = true;
        }
    }

    return bakery_product_photo_needs_from_rows($rows, $uploadDir, $uploadUrl, $hashes, $duplicateHashes);
}

/**
 * Same needs-a-photo report, using rows the page already loaded.
 *
 * @param list<array<string,mixed>> $rows
 * @param array<string,string>|null $hashes
 * @param array<string,true>|null $duplicateHashes
 * @return array{need:int,total:int,products:list<array<string,mixed>>}
 */
function bakery_product_photo_needs_from_rows(array $rows, $uploadDir, $uploadUrl, $hashes = null, $duplicateHashes = null) {
    if ($hashes === null) {
        $hashes = bakery_product_photo_duplicate_candidate_hashes($uploadDir);
    }
    if ($duplicateHashes === null) {
        $duplicateHashes = [];
        foreach (bakery_product_photo_hash_groups($hashes) as $hash => $paths) {
            if (count($paths) > 1) {
                $duplicateHashes[$hash] = true;
            }
        }
    }

    $pathCounts = [];
    foreach ($rows as $row) {
        $lineName = (string)($row['product_line_name'] ?? $row['line_name'] ?? '');
        if ($lineName === '' || strcasecmp($lineName, 'Retail') === 0) {
            continue;
        }
        $path = ltrim(str_replace('\\', '/', trim((string)($row['thumb_path'] ?? $row['file_path'] ?? ''))), '/');
        if ($path !== '') {
            $pathCounts[$path] = ($pathCounts[$path] ?? 0) + 1;
        }
    }

    $needed = [];
    $total = 0;
    foreach ($rows as $row) {
        $lineName = (string)($row['product_line_name'] ?? $row['line_name'] ?? '');
        if ($lineName === '' || strcasecmp($lineName, 'Retail') === 0) {
            continue;
        }
        $total++;
        $path = trim((string)($row['thumb_path'] ?? $row['file_path'] ?? ''));
        $normalized = ltrim(str_replace('\\', '/', $path), '/');
        $reason = null;
        if ($path === '') {
            $reason = 'missing';
        } elseif (bakery_product_photo_is_generic_path($path)) {
            $reason = 'generic';
        } else {
            $full = rtrim(str_replace('\\', '/', (string)$uploadDir), '/') . '/' . $normalized;
            if (!is_file($full)) {
                $reason = 'missing';
            } elseif (($pathCounts[$normalized] ?? 0) > 1) {
                $reason = 'duplicate';
            } else {
                // A file missing from the map has a unique size, so it has no copy.
                $hash = $hashes[$normalized] ?? null;
                if ($hash && isset($duplicateHashes[$hash])) {
                    $reason = 'duplicate';
                }
            }
        }
        if ($reason === null) {
            continue;
        }
        $display = $path !== ''
            ? bakery_product_photo_display_relative($path, $uploadDir, true)
            : '';
        $needed[] = [
            'id' => (int)$row['id'],
            'name' => (string)$row['name'],
            'reason' => $reason,
            'file_path' => $path,
            'image_url' => $display !== '' ? ($uploadUrl . ltrim($display, '/')) : null,
        ];
    }

    return [
        'need' => count($needed),
        'total' => $total,
        'products' => $needed,
    ];
}

/**
 * @return array{
 *   dry_run:bool,
 *   hashes:int,
 *   files:int,
 *   duplicate_rows:list<array<string,mixed>>,
 *   generic_rows:list<array<string,mixed>>,
 *   updates:list<array<string,mixed>>,
 *   unreferenced:list<string>
 * }
 */
function bakery_product_photo_dedupe_plan(PDO $db, $uploadDir, $apply = false) {
    $hashes = bakery_product_photo_hash_tree($uploadDir);
    $groups = bakery_product_photo_hash_groups($hashes);
    $canonicalByHash = [];
    foreach ($groups as $hash => $paths) {
        if (count($paths) < 2) {
            continue;
        }
        $canonical = bakery_product_photo_canonical_catalog_path($paths);
        if ($canonical !== null) {
            $canonicalByHash[$hash] = $canonical;
        }
    }

    $rows = [];
    if (function_exists('table_exists') && table_exists($db, 'product_images')) {
        $rows = $db->query(
            'SELECT id, product_id, filename, file_path, is_primary FROM product_images ORDER BY id'
        )->fetchAll(PDO::FETCH_ASSOC);
    }

    $duplicateRows = [];
    $genericRows = [];
    $updates = [];
    foreach ($rows as $row) {
        $path = ltrim(str_replace('\\', '/', (string)$row['file_path']), '/');

        if (bakery_product_photo_is_generic_path($path)) {
            $genericRows[] = $row;
        }

        $hash = $hashes[$path] ?? null;
        $isDuplicate = $hash && isset($groups[$hash]) && count($groups[$hash]) > 1;
        if ($isDuplicate) {
            $duplicateRows[] = $row + ['hash' => $hash];
        }
        if ($isDuplicate && isset($canonicalByHash[$hash]) && $canonicalByHash[$hash] !== $path) {
            $updates[] = [
                'id' => (int)$row['id'],
                'product_id' => (int)$row['product_id'],
                'from' => $path,
                'to' => $canonicalByHash[$hash],
                'filename' => basename($canonicalByHash[$hash]),
            ];
        }
    }

    if ($apply && $updates) {
        $db->beginTransaction();
        try {
            $stmt = $db->prepare('UPDATE product_images SET file_path = ?, filename = ? WHERE id = ?');
            foreach ($updates as $update) {
                $stmt->execute([$update['to'], $update['filename'], $update['id']]);
            }
            $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
        $rows = $db->query(
            'SELECT id, product_id, filename, file_path, is_primary FROM product_images ORDER BY id'
        )->fetchAll(PDO::FETCH_ASSOC);
    }

    $referenced = [];
    foreach ($rows as $row) {
        $path = ltrim(str_replace('\\', '/', (string)$row['file_path']), '/');
        $referenced[$path] = true;
        $small = bakery_product_photo_small_relative($path);
        if ($small !== '') {
            $referenced[$small] = true;
        }
    }

    $unreferenced = [];
    foreach ($hashes as $path => $hash) {
        if (!isset($referenced[$path])) {
            $unreferenced[] = $path;
        }
    }
    sort($unreferenced, SORT_STRING);

    return [
        'dry_run' => !$apply,
        'hashes' => count(array_unique(array_values($hashes))),
        'files' => count($hashes),
        'duplicate_rows' => $duplicateRows,
        'generic_rows' => $genericRows,
        'updates' => $updates,
        'unreferenced' => $unreferenced,
    ];
}

function bakery_product_photo_load_gd($imagePath) {
    $info = @getimagesize($imagePath);
    if (!$info) {
        $raw = @file_get_contents($imagePath);
        if ($raw === false) {
            return null;
        }
        $image = @imagecreatefromstring($raw);
        return $image ?: null;
    }

    $type = $info[2];
    switch ($type) {
        case IMAGETYPE_JPEG:
            $image = @imagecreatefromjpeg($imagePath);
            break;
        case IMAGETYPE_PNG:
            $image = @imagecreatefrompng($imagePath);
            break;
        case IMAGETYPE_WEBP:
            $image = function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($imagePath) : null;
            break;
        case IMAGETYPE_GIF:
            $image = @imagecreatefromgif($imagePath);
            break;
        default:
            $raw = @file_get_contents($imagePath);
            $image = $raw !== false ? @imagecreatefromstring($raw) : null;
            break;
    }
    if (!$image) {
        return null;
    }

    if ($type === IMAGETYPE_JPEG && function_exists('exif_read_data')) {
        $exif = @exif_read_data($imagePath);
        $orientation = (int)($exif['Orientation'] ?? 1);
        $image = bakery_product_photo_apply_orientation($image, $orientation);
    }

    return $image;
}

function bakery_product_photo_apply_orientation($image, $orientation) {
    switch ((int)$orientation) {
        case 2:
            imageflip($image, IMG_FLIP_HORIZONTAL);
            return $image;
        case 3:
            $rotated = imagerotate($image, 180, 0);
            imagedestroy($image);
            return $rotated ?: $image;
        case 4:
            imageflip($image, IMG_FLIP_VERTICAL);
            return $image;
        case 5:
            imageflip($image, IMG_FLIP_HORIZONTAL);
            $rotated = imagerotate($image, 270, 0);
            imagedestroy($image);
            return $rotated ?: $image;
        case 6:
            $rotated = imagerotate($image, 270, 0);
            imagedestroy($image);
            return $rotated ?: $image;
        case 7:
            imageflip($image, IMG_FLIP_HORIZONTAL);
            $rotated = imagerotate($image, 90, 0);
            imagedestroy($image);
            return $rotated ?: $image;
        case 8:
            $rotated = imagerotate($image, 90, 0);
            imagedestroy($image);
            return $rotated ?: $image;
        default:
            return $image;
    }
}

function bakery_product_photo_center_square($source) {
    $width = imagesx($source);
    $height = imagesy($source);
    if ($width < 1 || $height < 1) {
        return null;
    }
    $side = min($width, $height);
    $srcX = (int)(($width - $side) / 2);
    $srcY = (int)(($height - $side) / 2);
    $square = imagecreatetruecolor($side, $side);
    $white = imagecolorallocate($square, 255, 255, 255);
    imagefilledrectangle($square, 0, 0, $side, $side, $white);
    imagecopy($square, $source, 0, 0, $srcX, $srcY, $side, $side);
    return $square;
}

function bakery_product_photo_fit_square($square, $maxSide) {
    $side = imagesx($square);
    $target = min($side, (int)$maxSide);
    if ($target < 1) {
        return null;
    }
    if ($target === $side) {
        $copy = imagecreatetruecolor($side, $side);
        imagecopy($copy, $square, 0, 0, 0, 0, $side, $side);
        return $copy;
    }
    $resized = imagecreatetruecolor($target, $target);
    imagecopyresampled($resized, $square, 0, 0, 0, 0, $target, $target, $side, $side);
    return $resized;
}
