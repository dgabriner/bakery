<?php
/**
 * Photo Handler for Driver Delivery Photos
 * 
 * Handles photo uploads, thumbnail generation, and file management
 * for driver delivery documentation photos.
 * 
 * @package BakeryManagement
 * @version 1.0
 */

if (!defined('ACCESS_ALLOWED')) {
    die('Direct access not permitted');
}

/**
 * Browser URL for a file under the app's uploads directory.
 *
 * Uses BASE_URL (Live `/bake/`, Staging `/`) so thumbnails are not rooted at
 * `/uploads/...` on the host. A stored `/uploads/...` path or a legacy
 * `https://bakery.sourflour.org/uploads/...` URL is rewritten onto that base.
 * Pass $baseUrl in tests; web requests use the BASE_URL constant.
 */
function bakery_upload_display_url(string $bucket, string $storedPath, ?string $baseUrl = null): string
{
    $base = $baseUrl;
    if ($base === null) {
        $base = defined('BASE_URL') ? (string)BASE_URL : '/';
    }
    if ($base === '') {
        $base = '/';
    }
    $prefix = rtrim($base, '/') . '/uploads/';
    $storedPath = trim(str_replace('\\', '/', $storedPath));
    if (preg_match('#^https?://#i', $storedPath)) {
        $path = (string)(parse_url($storedPath, PHP_URL_PATH) ?? '');
        if ($path !== '' && preg_match('#/uploads/(.+)$#', $path, $matches)) {
            return $prefix . $matches[1];
        }
        return $storedPath;
    }
    if (preg_match('#(?:^|/)uploads/(.+)$#', $storedPath, $matches)) {
        return $prefix . $matches[1];
    }
    $bucket = trim($bucket, '/');
    $relative = ltrim($storedPath, '/');
    if ($bucket === '') {
        $tail = $relative;
    } elseif ($relative === '') {
        $tail = $bucket;
    } else {
        $tail = $bucket . '/' . $relative;
    }
    return $prefix . $tail;
}

/**
 * Driver, customer, and Before/After/Receipt token in a delivery photo name.
 * The filename is who took the photo. The driver_photos columns can be wrong.
 *
 * @return array{driver_id:int,customer_id:int,photo_type:string}|null
 */
function bakery_driver_photo_parse_filename(string $name): ?array
{
    if ($name === '' || !preg_match('/driver(\d+)_customer(\d+)_(Before|After|Receipt)(?:_|\.|$)/', $name, $matches)) {
        return null;
    }
    return [
        'driver_id' => (int)$matches[1],
        'customer_id' => (int)$matches[2],
        'photo_type' => $matches[3],
    ];
}

/**
 * Filename driver wins over driver_photos.driver_id.
 *
 * @param array<string, mixed> $photo
 */
function bakery_driver_photo_credited_driver_id(array $photo): int
{
    foreach (['filename', 'file_path', 'original_filename'] as $key) {
        $parsed = bakery_driver_photo_parse_filename((string)($photo[$key] ?? ''));
        if ($parsed !== null) {
            return $parsed['driver_id'];
        }
    }
    return (int)($photo['driver_id'] ?? 0);
}

/**
 * Path under uploads/driver_photos. Empty when the value leaves that folder.
 */
function bakery_driver_photo_relative_path(string $stored): string
{
    $stored = str_replace('\\', '/', trim($stored));
    if ($stored === '' || strpos($stored, "\0") !== false) {
        return '';
    }
    if (preg_match('#^https?://#i', $stored)) {
        $stored = (string)(parse_url($stored, PHP_URL_PATH) ?? '');
    }
    if (preg_match('#(?:^|/)uploads/driver_photos/(.+)$#', $stored, $matches)) {
        $stored = $matches[1];
    }
    $stored = ltrim($stored, '/');
    if ($stored === '' || strpos($stored, '..') !== false || !preg_match('#^[A-Za-z0-9._/-]+$#', $stored)) {
        return '';
    }
    return $stored;
}

/**
 * Login-gated display URL. Does not point at the public uploads folder.
 */
function bakery_driver_photo_url(string $stored, ?string $base = null): string
{
    if ($base === null) {
        $base = defined('BASE_URL') ? (string)BASE_URL : '/';
    }
    if ($base === '') {
        $base = '/';
    }
    $relative = bakery_driver_photo_relative_path($stored);
    return rtrim($base, '/') . '/driver_photo.php?file=' . rawurlencode($relative);
}

/**
 * Real file under uploads/driver_photos, or empty when it is missing or escapes.
 */
function bakery_driver_photo_disk_path(string $stored): string
{
    $relative = bakery_driver_photo_relative_path($stored);
    if ($relative === '') {
        return '';
    }
    $base = realpath(dirname(__DIR__) . '/uploads/driver_photos');
    if ($base === false) {
        return '';
    }
    $candidate = $base . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
    $real = realpath($candidate);
    if ($real === false || !is_file($real)) {
        return '';
    }
    $prefix = rtrim($base, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
    if (strpos($real, $prefix) !== 0) {
        return '';
    }
    return $real;
}

function bakery_driver_photo_mime(string $path): string
{
    $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
    switch ($ext) {
        case 'jpg':
        case 'jpeg':
            return 'image/jpeg';
        case 'png':
            return 'image/png';
        case 'webp':
            return 'image/webp';
        default:
            return 'image/jpeg';
    }
}

/**
 * @return array<string, mixed>|null
 */
function bakery_driver_photo_find(PDO $db, int $id, string $relative): ?array
{
    if (!function_exists('table_exists') || !table_exists($db, 'driver_photos')) {
        return null;
    }
    if ($id > 0) {
        $stmt = $db->prepare('SELECT * FROM driver_photos WHERE id = ? LIMIT 1');
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }
    if ($relative === '') {
        return null;
    }
    $stmt = $db->prepare(
        'SELECT * FROM driver_photos WHERE file_path = ? OR file_path = ? OR filename = ? LIMIT 1'
    );
    $stmt->execute([$relative, 'uploads/driver_photos/' . $relative, basename($relative)]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

/**
 * Manager and administrator may read any delivery photo. A driver may read
 * only the photo whose filename names their route identity. Logged-out and
 * other roles are refused before any path is resolved.
 *
 * @param array<string, mixed>|null $user
 * @return array{status:int,path:string,mime:string}
 */
function bakery_driver_photo_authorize(PDO $db, ?array $user, int $id, string $file): array
{
    $denied = static function (int $status): array {
        return ['status' => $status, 'path' => '', 'mime' => ''];
    };
    $role = strtolower(trim((string)($user['role_slug'] ?? '')));
    if ($user === null || $role === '') {
        return $denied(403);
    }
    $allowed = ['administrator', 'manager', 'driver', 'driver_assistant'];
    if (!in_array($role, $allowed, true)) {
        return $denied(403);
    }
    $relative = bakery_driver_photo_relative_path($file);
    if ($id <= 0 && $relative === '') {
        return $denied(404);
    }
    $row = bakery_driver_photo_find($db, $id, $relative);
    if ($row === null) {
        return $denied(404);
    }
    if ($role === 'driver' || $role === 'driver_assistant') {
        $deliveryDate = (string)($row['delivery_date'] ?? '');
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $deliveryDate)) {
            $deliveryDate = date('Y-m-d');
        }
        $workerId = function_exists('bakery_route_worker_driver_id')
            ? bakery_route_worker_driver_id($db, $user, $deliveryDate)
            : (int)($user['driver_id'] ?? 0);
        if ($workerId !== bakery_driver_photo_credited_driver_id($row)) {
            return $denied(403);
        }
    }
    $disk = bakery_driver_photo_disk_path((string)($row['file_path'] ?? ''));
    if ($disk === '') {
        return $denied(404);
    }
    return [
        'status' => 200,
        'path' => $disk,
        'mime' => bakery_driver_photo_mime($disk),
    ];
}

/**
 * Parse a PHP memory_limit value. -1 means the limit is disabled.
 */
function bakery_photo_parse_memory_limit(string $raw): int
{
    $raw = trim($raw);
    if ($raw === '' || $raw === '-1') {
        return -1;
    }
    $unit = strtolower(substr($raw, -1));
    $number = (float)$raw;
    if ($unit === 'g') {
        return (int)round($number * 1024 * 1024 * 1024);
    }
    if ($unit === 'm') {
        return (int)round($number * 1024 * 1024);
    }
    if ($unit === 'k') {
        return (int)round($number * 1024);
    }
    return (int)round($number);
}

/**
 * GD decodes the whole frame before it can shrink it. A 12MP Android still
 * is about 75MB of bitmaps, which exhausts a 128M PHP limit and the driver
 * sees a memory error instead of a saved photo. Skip that decode.
 */
function bakery_photo_gd_decode_allowed(int $width, int $height, ?int $memoryLimitBytes = null): bool
{
    if ($width < 1 || $height < 1 || $width > 16000 || $height > 16000) {
        return false;
    }
    $limit = $memoryLimitBytes === null ? bakery_photo_parse_memory_limit((string)ini_get('memory_limit')) : $memoryLimitBytes;
    $pixels = $width * $height;
    $longEdge = max($width, $height);
    $destPixels = $pixels;
    if ($longEdge > 1920) {
        $scale = 1920 / $longEdge;
        $destPixels = (int)max(1, round($width * $scale) * round($height * $scale));
    }
    // Truecolor source plus destination, about 5 bytes per pixel, plus room for PHP.
    $needed = ($pixels + $destPixels) * 5;
    $headroom = 64 * 1024 * 1024;
    if ($limit < 0) {
        return $needed <= 96 * 1024 * 1024;
    }
    return $needed + $headroom < $limit;
}

class PhotoHandler {
    
    private $uploadDir;
    private $maxSize;
    private $allowedTypes;
    private $thumbSize;
    
    public function __construct() {
        $this->uploadDir = dirname(__FILE__) . '/../uploads/driver_photos/';
        $this->maxSize = 10 * 1024 * 1024; // 10MB
        $this->allowedTypes = ['image/jpeg', 'image/jpg', 'image/png', 'image/webp'];
        $this->thumbSize = 300; // pixels
        
        // Create directories if they don't exist
        $this->ensureDirectoriesExist();
    }
    
    /**
     * Process uploaded photo file
     * 
     * @param array $file $_FILES array element
     * @param int $driverId Driver ID
     * @param int $customerId Customer ID  
     * @param string $photoType Photo category (Before, After, Receipt)
     * @param string $notes Optional notes
     * @param float $latitude Optional GPS latitude
     * @param float $longitude Optional GPS longitude
     * @return array Result with success status and data
     */
    public function processUpload($file, $driverId, $customerId, $photoType = 'Before', $notes = '', $latitude = null, $longitude = null) {
        try {
            // Validate file
            $validation = $this->validateFile($file);
            if (!$validation['valid']) {
                return ['success' => false, 'error' => $validation['error']];
            }
            
            // Generate unique filename
            $filename = $this->generateFilename($file['name'], $driverId, $customerId, $photoType);
            
            // Create year/month directory structure
            $yearMonth = date('Y/m');
            $targetDir = $this->uploadDir . $yearMonth . '/';
            
            if (!is_dir($targetDir)) {
                if (!@mkdir($targetDir, 0755, true)) {
                    return ['success' => false, 'error' => 'Failed to create upload directory'];
                }
            }
            
            $targetPath = $targetDir . $filename;
            
            // Move uploaded file
            if (!@move_uploaded_file($file['tmp_name'], $targetPath)) {
                return ['success' => false, 'error' => 'Failed to save uploaded file'];
            }
            
            // Optimize main image
            $this->optimizeImage($targetPath, $file['type']);
            
            // Get final file size
            $finalSize = @filesize($targetPath);
            if ($finalSize === false) {
                $finalSize = $file['size']; // Fallback to original size
            }
            $sha256 = hash_file('sha256', $targetPath);

            return [
                'success' => true,
                'data' => [
                    'filename' => $filename,
                    'original_filename' => $file['name'],
                    'file_path' => $yearMonth . '/' . $filename,
                    'thumbnail_path' => null, // No longer generating thumbnails
                    'file_size' => $finalSize,
                    'mime_type' => $file['type'],
                    'photo_type' => $photoType,
                    'latitude' => $latitude,
                    'longitude' => $longitude,
                    'notes' => $notes,
                    'sha256' => is_string($sha256) ? $sha256 : null,
                ]
            ];
            
        } catch (Exception $e) {
            error_log("Photo upload error: " . $e->getMessage());
            return ['success' => false, 'error' => 'Photo upload failed: ' . $e->getMessage()];
        }
    }
    
    /**
     * Validate uploaded file
     * 
     * @param array $file $_FILES array element
     * @return array Validation result
     */
    private function validateFile($file) {
        // Check for upload errors
        if ($file['error'] !== UPLOAD_ERR_OK) {
            $errors = [
                UPLOAD_ERR_INI_SIZE => 'File too large (exceeds server limit)',
                UPLOAD_ERR_FORM_SIZE => 'File too large (exceeds form limit)',
                UPLOAD_ERR_PARTIAL => 'File upload incomplete',
                UPLOAD_ERR_NO_FILE => 'No file uploaded',
                UPLOAD_ERR_NO_TMP_DIR => 'Server configuration error (no temp directory)',
                UPLOAD_ERR_CANT_WRITE => 'Server configuration error (cannot write file)',
                UPLOAD_ERR_EXTENSION => 'Upload blocked by server extension'
            ];
            
            $errorMsg = $errors[$file['error']] ?? 'Unknown upload error';
            error_log("Photo upload error: " . $errorMsg . " (Error code: " . $file['error'] . ")");
            
            return [
                'valid' => false, 
                'error' => $errorMsg
            ];
        }
        
        // Check file size
        if ($file['size'] > $this->maxSize) {
            error_log("Photo upload error: File too large. Size: " . $file['size'] . ", Max: " . $this->maxSize);
            return [
                'valid' => false,
                'error' => 'File too large. Maximum size: ' . $this->formatFileSize($this->maxSize)
            ];
        }
        
        // Enhanced MIME type detection for mobile uploads
        $detectedMimeType = null;
        
        // Try multiple methods to detect MIME type
        if (function_exists('finfo_open')) {
            $finfo = finfo_open(FILEINFO_MIME_TYPE);
            $detectedMimeType = finfo_file($finfo, $file['tmp_name']);
            finfo_close($finfo);
            error_log("Photo upload debug - Detected MIME type (finfo): " . $detectedMimeType);
        }
        
        // Fallback to browser-provided MIME type if finfo fails
        if (!$detectedMimeType || $detectedMimeType === 'application/octet-stream') {
            $detectedMimeType = $file['type'];
            error_log("Photo upload debug - Using browser MIME type: " . $detectedMimeType);
        }
        
        // Extended allowed types for mobile compatibility
        $allowedTypes = [
            'image/jpeg', 'image/jpg', 'image/png', 'image/webp', 'image/gif',
            'image/heic', 'image/heif'  // iOS formats
        ];
        
        if (!in_array($detectedMimeType, $allowedTypes)) {
            error_log("Photo upload error: Invalid MIME type: " . $detectedMimeType);
            return [
                'valid' => false,
                'error' => 'Invalid file type. Detected: ' . $detectedMimeType . '. Allowed: JPEG, PNG, WebP, GIF, HEIC'
            ];
        }
        
        // Additional security check - verify it's actually an image
        $imageInfo = @getimagesize($file['tmp_name']);
        if ($imageInfo === false) {
            error_log("Photo upload error: File is not a valid image. getimagesize failed.");
            
            // For HEIC/HEIF files, getimagesize might fail but file could still be valid
            if (in_array($detectedMimeType, ['image/heic', 'image/heif'])) {
                error_log("Photo upload debug: HEIC/HEIF file detected, allowing despite getimagesize failure");
                return ['valid' => true];
            }
            
            return [
                'valid' => false,
                'error' => 'File is not a valid image or is corrupted'
            ];
        }
        
        error_log("Photo upload debug: Validation passed. Image info: " . print_r($imageInfo, true));
        return ['valid' => true];
    }
    
    /**
     * Generate unique filename
     * 
     * @param string $originalName Original filename
     * @param int $driverId Driver ID
     * @param int $customerId Customer ID
     * @param string $photoType Photo type
     * @return string Generated filename
     */
    private function generateFilename($originalName, $driverId, $customerId, $photoType) {
        // Image extensions only. The client name is untrusted: an image with a
        // script tail named photo.php would otherwise be stored as .php.
        $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        if (!in_array($extension, ['jpg', 'jpeg', 'png', 'webp', 'gif', 'heic', 'heif'], true)) {
            $extension = 'jpg';
        }
        $timestamp = date('Ymd_His');
        $unique = substr(md5(uniqid(rand(), true)), 0, 8);
        $safeType = preg_replace('/[^A-Za-z0-9_-]/', '', (string)$photoType) ?: 'Photo';
        
        return "driver{$driverId}_customer{$customerId}_{$safeType}_{$timestamp}_{$unique}.{$extension}";
    }
    
    /**
     * Optimize main image for storage
     * 
     * @param string $imagePath Image file path
     * @param string $mimeType MIME type
     */
    private function optimizeImage($imagePath, $mimeType) {
        try {
            $imageInfo = getimagesize($imagePath);
            if (!$imageInfo) return;
            
            list($width, $height, $type) = $imageInfo;
            
            // Skip optimization if image is already small enough
            if ($width <= 1920 && $height <= 1920 && filesize($imagePath) <= 2 * 1024 * 1024) {
                return;
            }
            
            // Calculate new dimensions (max 1920px on longest side)
            $maxDimension = 1920;
            if ($width > $height) {
                $newWidth = min($width, $maxDimension);
                $newHeight = intval($height * $newWidth / $width);
            } else {
                $newHeight = min($height, $maxDimension);
                $newWidth = intval($width * $newHeight / $height);
            }
            
            // Only resize if necessary. A full-resolution phone still can exhaust
            // the process while GD decodes it, which the driver sees as a photo
            // memory error. Keep the original file instead of failing the upload.
            if ($newWidth < $width || $newHeight < $height) {
                if (!bakery_photo_gd_decode_allowed((int)$width, (int)$height)) {
                    error_log('Photo optimization skipped: bitmap is too large for the memory limit');
                    return;
                }
                $this->resizeImage($imagePath, $newWidth, $newHeight, $type);
            }
            
        } catch (Throwable $e) {
            error_log("Image optimization error: " . $e->getMessage());
        }
    }
    
    /**
     * Resize image in place
     * 
     * @param string $imagePath Image file path
     * @param int $newWidth New width
     * @param int $newHeight New height
     * @param int $imageType Image type constant
     */
    private function resizeImage($imagePath, $newWidth, $newHeight, $imageType) {
        // Create source image
        switch ($imageType) {
            case IMAGETYPE_JPEG:
                $source = imagecreatefromjpeg($imagePath);
                break;
            case IMAGETYPE_PNG:
                $source = imagecreatefrompng($imagePath);
                break;
            case IMAGETYPE_WEBP:
                $source = imagecreatefromwebp($imagePath);
                break;
            default:
                return;
        }
        
        if (!$source) return;
        
        list($width, $height) = getimagesize($imagePath);
        
        // Create new image
        $resized = imagecreatetruecolor($newWidth, $newHeight);
        
        // Preserve transparency for PNG
        if ($imageType == IMAGETYPE_PNG) {
            imagealphablending($resized, false);
            imagesavealpha($resized, true);
            $transparent = imagecolorallocatealpha($resized, 255, 255, 255, 127);
            imagefilledrectangle($resized, 0, 0, $newWidth, $newHeight, $transparent);
        }
        
        // Resize
        imagecopyresampled($resized, $source, 0, 0, 0, 0, $newWidth, $newHeight, $width, $height);
        
        // Save over original
        switch ($imageType) {
            case IMAGETYPE_JPEG:
                imagejpeg($resized, $imagePath, 85);
                break;
            case IMAGETYPE_PNG:
                imagepng($resized, $imagePath, 6);
                break;
            case IMAGETYPE_WEBP:
                imagewebp($resized, $imagePath, 85);
                break;
        }
        
        // Clean up
        imagedestroy($source);
        imagedestroy($resized);
    }
    
    /**
     * Get photo URL for display
     * 
     * @param string $filePath File path from database
     * @param bool $thumbnail Whether to get thumbnail version (ignored - always returns main image)
     * @return string Full URL to photo
     */
    public function getPhotoUrl($filePath, $thumbnail = false) {
        // CSS sizes the main image. The handler checks login before reading the file.
        return bakery_driver_photo_url((string)$filePath);
    }
    
    /**
     * Get photo URL with fallback handling for dual environments
     * 
     * @param string $filePath File path from database
     * @param bool $thumbnail Whether to get thumbnail version (ignored - always returns main image)
     * @return array Array with primary URL and fallback URL
     */
    public function getPhotoUrlWithFallback($filePath, $thumbnail = false) {
        $url = $this->getPhotoUrl($filePath, $thumbnail);
        return [
            'primary' => $url,
            'fallback' => $url,
        ];
    }
    
    /**
     * Save photo metadata to database
     * 
     * @param PDO $db Database connection
     * @param int $driverId Driver ID
     * @param int $customerId Customer ID
     * @param array $photoData Photo data from processUpload
     * @return array Result with success status and photo ID
     */
    public function saveToDatabase($db, $driverId, $customerId, $photoData) {
        try {
            $deliveryDate = $photoData['delivery_date'] ?? date('Y-m-d');
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$deliveryDate)) {
                $deliveryDate = date('Y-m-d');
            }

            $clientRequestId = '';
            if (function_exists('bakery_normalize_client_request_id')) {
                $clientRequestId = bakery_normalize_client_request_id($photoData['client_request_id'] ?? '');
            } else {
                $clientRequestId = trim((string)($photoData['client_request_id'] ?? ''));
                if (strlen($clientRequestId) > 64) {
                    $clientRequestId = '';
                }
            }
            $hasClientRequestCol = function_exists('column_exists')
                && column_exists($db, 'driver_photos', 'client_request_id');
            $tailCols = '';
            $tailVals = '';
            $tailParams = [];
            $hasSha = function_exists('column_exists') && column_exists($db, 'driver_photos', 'sha256');
            $hasCaptureCol = function_exists('column_exists') && column_exists($db, 'driver_photos', 'captured_at');
            if ($hasSha) {
                $tailCols .= ', sha256';
                $tailVals .= ', ?';
                $tailParams[] = $photoData['sha256'] ?? null;
            }
            if ($hasCaptureCol) {
                $tailCols .= ', captured_at, capture_source';
                $tailVals .= ', ?, ?';
                $tailParams[] = $photoData['captured_at'] ?? null;
                $tailParams[] = $photoData['capture_source'] ?? null;
            }

            $baseParams = [
                $driverId,
                $customerId,
                $deliveryDate,
                $photoData['filename'],
                $photoData['original_filename'],
                $photoData['file_path'],
                $photoData['thumbnail_path'],
                $photoData['file_size'],
                $photoData['mime_type'],
                $photoData['photo_type'],
                $photoData['latitude'],
                $photoData['longitude'],
                $photoData['notes'],
            ];
            if ($hasClientRequestCol && $clientRequestId !== '') {
                $stmt = $db->prepare("
                    INSERT INTO driver_photos
                    (driver_id, customer_id, delivery_date, filename, original_filename, file_path, thumbnail_path,
                     file_size, mime_type, photo_type, latitude, longitude, notes, client_request_id{$tailCols})
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?{$tailVals})
                ");
                $result = $stmt->execute(array_merge($baseParams, [$clientRequestId], $tailParams));
            } else {
                $stmt = $db->prepare("
                    INSERT INTO driver_photos
                    (driver_id, customer_id, delivery_date, filename, original_filename, file_path, thumbnail_path,
                     file_size, mime_type, photo_type, latitude, longitude, notes{$tailCols})
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?{$tailVals})
                ");
                $result = $stmt->execute(array_merge($baseParams, $tailParams));
            }

            if ($result) {
                $photoId = (int)$db->lastInsertId();
                if ($photoId > 0 && $hasSha && function_exists('bakery_photo_integrity_apply')) {
                    bakery_photo_integrity_apply($db, $photoId);
                }
                return ['success' => true, 'photo_id' => $photoId];
            } else {
                return ['success' => false, 'error' => 'Failed to save photo to database'];
            }

        } catch (Exception $e) {
            error_log("Database save error: " . $e->getMessage());
            return ['success' => false, 'error' => 'Database error: ' . $e->getMessage()];
        }
    }
    
    /**
     * Confirm driver/customer/daily_order assignment for a delivery date.
     *
     * @return array|null Assignment row with customer_name and route_order, or null
     */
    public function verifyDeliveryAssignment(PDO $db, $driverId, $customerId, $dailyOrderId, $date) {
        try {
            $stmt = $db->prepare("
                SELECT doa.id AS assignment_id,
                       c.name AS customer_name,
                       doa.route_order,
                       doa.delivery_status
                FROM daily_order_assignments doa
                INNER JOIN daily_orders do ON do.id = doa.daily_order_id
                INNER JOIN customers c ON do.customer_id = c.id
                WHERE doa.driver_id = ?
                  AND do.customer_id = ?
                  AND do.id = ?
                  AND do.order_date = ?
                LIMIT 1
            ");
            $stmt->execute([(int)$driverId, (int)$customerId, (int)$dailyOrderId, $date]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            return $row ?: null;
        } catch (Exception $e) {
            error_log('Assignment verification error: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Standard JSON payload after a successful upload (UX confirmation).
     */
    public function buildUploadSuccessResponse(array $assignment, array $photoData, $photoId) {
        return [
            'success' => true,
            'photo_id' => (int)$photoId,
            'message' => sprintf(
                'Photo saved for %s (stop #%s)',
                $assignment['customer_name'],
                $assignment['route_order']
            ),
            'assignment' => [
                'customer_name' => $assignment['customer_name'],
                'route_order' => (int)$assignment['route_order'],
                'daily_order_id' => (int)($photoData['daily_order_id'] ?? 0),
            ],
            'photo' => [
                'photo_type' => $photoData['photo_type'],
                'file_path' => $photoData['file_path'],
            ],
        ];
    }

    /**
     * Get photos for a specific driver and date
     * 
     * @param PDO $db Database connection
     * @param int $driverId Driver ID
     * @param string $date Date (Y-m-d format)
     * @param int $customerId Optional customer filter
     * @return array Photos data
     */
    public function getPhotos($db, $driverId, $date, $customerId = null) {
        try {
            if ($customerId) {
                $stmt = $db->prepare("
                    SELECT p.*, c.name as customer_name, c.address as customer_address
                    FROM driver_photos p
                    JOIN customers c ON p.customer_id = c.id
                    WHERE p.customer_id = ? AND p.delivery_date = ?
                    ORDER BY p.created_at DESC
                ");
                $stmt->execute([(int)$customerId, $date]);
                return $stmt->fetchAll(PDO::FETCH_ASSOC);
            }

            $query = "
                SELECT p.*, c.name as customer_name, c.address as customer_address
                FROM driver_photos p
                JOIN customers c ON p.customer_id = c.id
                WHERE p.driver_id = ? AND p.delivery_date = ?
                ORDER BY p.created_at DESC
            ";

            $stmt = $db->prepare($query);
            $stmt->execute([$driverId, $date]);

            return $stmt->fetchAll(PDO::FETCH_ASSOC);

        } catch (Exception $e) {
            error_log("Get photos error: " . $e->getMessage());
            return [];
        }
    }

    /**
     * Format photos for JSON clients (with display URLs).
     */
    public function formatPhotosForClient(array $rows) {
        $photos = [];
        foreach ($rows as $row) {
            $urls = $this->getPhotoUrlWithFallback($row['file_path']);
            $photos[] = [
                'id' => (int)$row['id'],
                'photo_type' => $row['photo_type'] ?? 'Photo',
                'notes' => $row['notes'] ?? '',
                'created_at' => $row['created_at'] ?? '',
                'url' => $urls['primary'],
                'fallback_url' => $urls['fallback'],
                'customer_name' => $row['customer_name'] ?? '',
            ];
        }
        return $photos;
    }

    /**
     * Delete a photo owned by a driver (DB row + file on disk).
     *
     * @return array{success:bool,error?:string}
     */
    public function deletePhoto(PDO $db, $photoId, $driverId) {
        try {
            $photoId = (int)$photoId;
            $driverId = (int)$driverId;
            if ($photoId <= 0 || $driverId <= 0) {
                return ['success' => false, 'error' => 'Invalid photo or driver'];
            }

            $stmt = $db->prepare(
                'SELECT id, file_path, thumbnail_path FROM driver_photos WHERE id = ? AND driver_id = ? LIMIT 1'
            );
            $stmt->execute([$photoId, $driverId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                return ['success' => false, 'error' => 'Photo not found'];
            }

            $del = $db->prepare('DELETE FROM driver_photos WHERE id = ? AND driver_id = ?');
            $del->execute([$photoId, $driverId]);

            $paths = array_filter([
                $this->uploadDir . ($row['file_path'] ?? ''),
                !empty($row['thumbnail_path']) ? $this->uploadDir . $row['thumbnail_path'] : null,
            ]);
            foreach ($paths as $path) {
                if (is_string($path) && $path !== $this->uploadDir && is_file($path)) {
                    @unlink($path);
                }
            }

            return ['success' => true];
        } catch (Exception $e) {
            error_log('Delete photo error: ' . $e->getMessage());
            return ['success' => false, 'error' => 'Failed to delete photo'];
        }
    }
    
    /**
     * Format file size for human reading
     * 
     * @param int $bytes File size in bytes
     * @return string Formatted size
     */
    private function formatFileSize($bytes) {
        $units = ['B', 'KB', 'MB', 'GB'];
        $factor = floor((strlen($bytes) - 1) / 3);
        return sprintf("%.1f", $bytes / pow(1024, $factor)) . ' ' . $units[$factor];
    }
    
    /**
     * Ensure required directories exist
     */
    private function ensureDirectoriesExist() {
        $dirs = [
            $this->uploadDir,
            $this->uploadDir . date('Y/'),
            $this->uploadDir . date('Y/m/')
        ];
        
        foreach ($dirs as $dir) {
            if (!is_dir($dir)) {
                mkdir($dir, 0755, true);
            }
        }
    }
}

require_once __DIR__ . '/photo_integrity.php'; 