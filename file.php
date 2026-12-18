<?php
/**
 * เปิดไฟล์ที่อัปโหลด — ตรวจสิทธิ์ก่อนทุกครั้ง (โฟลเดอร์ uploads ถูกปิดไม่ให้เข้าถึงตรง)
 */
require __DIR__ . '/inc/bootstrap.php';
require __DIR__ . '/inc/upload.php';

$rel = (string) get('f');
$public = ['uploads/logo/', 'uploads/tracking_reports/'];
$isPublic = false;
foreach ($public as $p) {
    if (strpos($rel, $p) === 0) $isPublic = true;
}
if (!$isPublic && !current_user()) {
    http_response_code(403);
    exit('ไม่มีสิทธิ์เข้าถึงไฟล์นี้');
}

$path = upload_real_path($rel);
if (!$path) {
    http_response_code(404);
    exit('ไม่พบไฟล์');
}

$ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
$types = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'pdf' => 'application/pdf'];
if (!isset($types[$ext])) {
    http_response_code(403);
    exit('ไม่อนุญาตให้เปิดไฟล์ชนิดนี้');
}

header_remove('Content-Security-Policy');
header("Content-Security-Policy: default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; object-src 'self'; plugin-types application/pdf");
header('Content-Type: ' . $types[$ext]);
header('Content-Length: ' . filesize($path));
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, max-age=3600');
$name = basename($path);
header('Content-Disposition: ' . (get('download') ? 'attachment' : 'inline') . '; filename="' . $name . '"');
readfile($path);
