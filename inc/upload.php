<?php
/**
 * อัปโหลดไฟล์อย่างปลอดภัย
 * - ตรวจชนิดไฟล์จากเนื้อไฟล์จริง (ไม่เชื่อนามสกุล)
 * - ตั้งชื่อใหม่แบบสุ่ม
 * - รูปภาพถูกบันทึกใหม่ (ตัดข้อมูลแฝงทิ้ง) และย่อขนาดถ้าใหญ่เกิน
 */

class UploadError extends RuntimeException {}

function upload_present($field)
{
    return isset($_FILES[$field]) && is_array($_FILES[$field]) && ($_FILES[$field]['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;
}

function upload_check(array $f, $maxBytes)
{
    if (is_array($f['error'] ?? null)) throw new UploadError('รูปแบบไฟล์ไม่ถูกต้อง');
    $err = (int) ($f['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) throw new UploadError('ไฟล์มีขนาดใหญ่เกินไป');
    if ($err !== UPLOAD_ERR_OK) throw new UploadError('อัปโหลดไฟล์ไม่สำเร็จ');
    if (!is_uploaded_file($f['tmp_name'])) throw new UploadError('ไฟล์ไม่ถูกต้อง');
    if ($f['size'] > $maxBytes) throw new UploadError('ไฟล์ต้องมีขนาดไม่เกิน ' . round($maxBytes / 1048576) . ' MB');
}

function upload_mime($path)
{
    if (function_exists('finfo_open')) {
        $fi = finfo_open(FILEINFO_MIME_TYPE);
        $m = finfo_file($fi, $path);
        finfo_close($fi);
        return $m ?: '';
    }
    return function_exists('mime_content_type') ? (string) mime_content_type($path) : '';
}

/**
 * โฟลเดอร์หลักที่มีโฟลเดอร์ uploads อยู่ข้างใน
 * - ปกติ = โฟลเดอร์ระบบ
 * - ตั้ง env UPLOAD_DIR ได้ / บน Vercel (ไฟล์ระบบอ่านอย่างเดียว) ใช้โฟลเดอร์ชั่วคราว
 */
function upload_root()
{
    $env = env_val('UPLOAD_DIR');
    if ($env) return rtrim($env, '/\\');
    if (env_val('VERCEL')) return rtrim(sys_get_temp_dir(), '/\\') . '/parcel2';
    return APP_ROOT;
}

function upload_dir($sub)
{
    $sub = preg_replace('/[^a-z0-9_]/', '', $sub);
    $dir = upload_root() . '/uploads/' . $sub;
    if (!is_dir($dir) && !mkdir($dir, 0755, true)) {
        throw new UploadError('ไม่สามารถสร้างโฟลเดอร์เก็บไฟล์ได้');
    }
    return [$dir, 'uploads/' . $sub];
}

function random_name($prefix, $ext)
{
    return $prefix . '_' . date('Ymd_His') . '_' . bin2hex(random_bytes(6)) . '.' . $ext;
}

/** บันทึกรูปภาพ คืนค่า path เช่น uploads/asset_images/xxx.jpg */
function save_image_upload(array $f, $sub, $maxBytes = 5242880, $maxDim = 1600)
{
    upload_check($f, $maxBytes);
    $mime = upload_mime($f['tmp_name']);
    $map = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
    if (!isset($map[$mime]) || !@getimagesize($f['tmp_name'])) {
        throw new UploadError('รองรับเฉพาะรูปภาพ JPG, PNG หรือ WEBP');
    }
    list($dir, $rel) = upload_dir($sub);

    // บันทึกรูปใหม่ด้วย GD (ถ้ามี) เพื่อตัดโค้ดแฝง + ย่อขนาด
    if (function_exists('imagecreatefromstring')) {
        $src = @imagecreatefromstring(file_get_contents($f['tmp_name']));
        if ($src) {
            $w = imagesx($src);
            $h = imagesy($src);
            $scale = min(1, $maxDim / max($w, $h));
            $nw = max(1, (int) round($w * $scale));
            $nh = max(1, (int) round($h * $scale));
            $dst = imagecreatetruecolor($nw, $nh);
            $keepAlpha = ($mime === 'image/png');
            if ($keepAlpha) {
                imagealphablending($dst, false);
                imagesavealpha($dst, true);
            } else {
                imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255));
            }
            imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);
            $ext = $keepAlpha ? 'png' : 'jpg';
            $name = random_name($sub, $ext);
            $ok = $keepAlpha ? imagepng($dst, "$dir/$name", 6) : imagejpeg($dst, "$dir/$name", 85);
            imagedestroy($src);
            imagedestroy($dst);
            if ($ok) return "$rel/$name";
        }
    }
    $name = random_name($sub, $map[$mime]);
    if (!move_uploaded_file($f['tmp_name'], "$dir/$name")) throw new UploadError('บันทึกไฟล์ไม่สำเร็จ');
    return "$rel/$name";
}

/** บันทึกไฟล์ PDF */
function save_pdf_upload(array $f, $sub, $maxBytes = 10485760)
{
    upload_check($f, $maxBytes);
    $mime = upload_mime($f['tmp_name']);
    $head = (string) @file_get_contents($f['tmp_name'], false, null, 0, 5);
    if ($mime !== 'application/pdf' || strpos($head, '%PDF') !== 0) {
        throw new UploadError('รองรับเฉพาะไฟล์ PDF');
    }
    list($dir, $rel) = upload_dir($sub);
    $name = random_name($sub, 'pdf');
    if (!move_uploaded_file($f['tmp_name'], "$dir/$name")) throw new UploadError('บันทึกไฟล์ไม่สำเร็จ');
    return "$rel/$name";
}

/** แปลง path ที่เก็บในฐานข้อมูลเป็นไฟล์จริง (เฉพาะในโฟลเดอร์ uploads เท่านั้น) */
function upload_real_path($rel)
{
    $rel = (string) $rel;
    if ($rel === '' || strpos($rel, 'uploads/') !== 0 || strpos($rel, '..') !== false || strpos($rel, "\0") !== false) {
        return null;
    }
    // หาในระบบใหม่ก่อน ถ้าไม่พบให้หาในโฟลเดอร์ uploads ของระบบ parcel เดิม (ข้อมูลที่ยังไม่ได้ย้าย)
    foreach (array_unique([upload_root(), APP_ROOT, dirname(APP_ROOT) . '/parcel']) as $root) {
        $base = realpath($root . '/uploads');
        $real = realpath($root . '/' . $rel);
        if ($base && $real && strpos($real, $base . DIRECTORY_SEPARATOR) === 0 && is_file($real)) {
            return $real;
        }
    }
    return null;
}

function delete_upload($rel)
{
    // ลบเฉพาะไฟล์ในระบบใหม่ ไม่แตะไฟล์ของระบบเดิม
    $p = upload_real_path($rel);
    $base = realpath(upload_root() . '/uploads');
    if ($p && $base && strpos($p, $base . DIRECTORY_SEPARATOR) === 0) @unlink($p);
}
