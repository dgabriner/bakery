<?php
/**
 * Secure delivery photo serving for authenticated portal customers.
 * Does not expose filesystem paths; verifies customer ownership server-side.
 */
define('ACCESS_ALLOWED', true);

require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/database.php';
require_once __DIR__ . '/includes/customer_delivery.php';
require_once __DIR__ . '/includes/customer_billing.php';

function bakery_portal_photo_deny(int $status, string $message): void {
    http_response_code($status);
    header('Content-Type: text/plain; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, no-store');
    echo $message;
    exit;
}

/**
 * 300 px JPEG beside the original, made once on first request.
 */
function bakery_portal_photo_thumb_path(string $path): string {
    $thumbDir = dirname($path) . DIRECTORY_SEPARATOR . 'thumbs';
    $thumbPath = $thumbDir . DIRECTORY_SEPARATOR . pathinfo($path, PATHINFO_FILENAME) . '.jpg';
    if (is_file($thumbPath) && filemtime($thumbPath) >= filemtime($path)) {
        return $thumbPath;
    }
    if (!function_exists('imagecreatefromstring') || !function_exists('imagejpeg')) {
        return '';
    }
    $info = @getimagesize($path);
    $width = is_array($info) ? (int)$info[0] : 0;
    $height = is_array($info) ? (int)$info[1] : 0;
    if ($width < 1 || $height < 1 || ($width * $height) > 6000000) {
        return '';
    }
    $source = @imagecreatefromstring((string)file_get_contents($path));
    if (!$source) {
        return '';
    }
    $scale = min(1, 300 / max($width, $height));
    $thumbWidth = max(1, (int)round($width * $scale));
    $thumbHeight = max(1, (int)round($height * $scale));
    $thumb = imagecreatetruecolor($thumbWidth, $thumbHeight);
    imagecopyresampled($thumb, $source, 0, 0, 0, 0, $thumbWidth, $thumbHeight, $width, $height);
    imagedestroy($source);
    if (!is_dir($thumbDir) && !@mkdir($thumbDir, 0755, true) && !is_dir($thumbDir)) {
        imagedestroy($thumb);
        return '';
    }
    $saved = @imagejpeg($thumb, $thumbPath, 70);
    imagedestroy($thumb);
    return $saved ? $thumbPath : '';
}

$customer = bakery_portal_customer($db);
if (!$customer) {
    bakery_portal_photo_deny(401, 'Unauthorized');
}

$customerId = (int)$customer['id'];
$photoId = (int)($_GET['id'] ?? 0);

if ($photoId <= 0) {
    bakery_portal_photo_deny(400, 'Invalid photo');
}

$owned = bakery_customer_delivery_photo_for_customer($db, $customerId, $photoId);
if (!$owned) {
    bakery_portal_photo_deny(404, 'Photo not found');
}

$photo = bakery_portal_photo_for_customer_delivery($db, $customerId, $photoId);
if (!$photo) {
    bakery_portal_photo_deny(404, 'Photo not found');
}

$realFile = bakery_portal_photo_disk_path($photo);
if ($realFile === '') {
    bakery_portal_photo_deny(404, 'Photo unavailable');
}

$mime = bakery_driver_photo_mime($realFile);
$path = $realFile;
if ((string)($_GET['size'] ?? '') === 'thumb') {
    $thumbPath = bakery_portal_photo_thumb_path($realFile);
    if ($thumbPath !== '') {
        $path = $thumbPath;
        $mime = 'image/jpeg';
    }
}

header('Content-Type: ' . $mime);
header('Content-Length: ' . (string)filesize($path));
header('Cache-Control: private, max-age=3600');
header('X-Content-Type-Options: nosniff');
header('Content-Disposition: inline; filename="' . basename($path) . '"');

readfile($path);
exit;
