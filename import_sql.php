<?php
/**
 * นำเข้าข้อมูลจากไฟล์ SQL ของ MySQL (ไฟล์สำรองจาก phpMyAdmin / Navicat / mysqldump) เข้าฐานข้อมูล Neon
 * เฉพาะผู้ดูแลระบบ (ผ่านการตรวจสิทธิ์และ CSRF ตามปกติ)
 */
require __DIR__ . '/inc/bootstrap.php';
require __DIR__ . '/inc/importer.php';
require_role('admin');
@set_time_limit(300);
@ini_set('memory_limit', '512M');
$pdo = db();

$result = null;
$error = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (!is_pg()) throw new RuntimeException('หน้านี้ใช้กับฐานข้อมูล Neon (PostgreSQL) เท่านั้น — สำหรับ MySQL ให้นำเข้าผ่าน phpMyAdmin');
        if (post('confirm') !== 'ยืนยัน') throw new RuntimeException('กรุณาพิมพ์คำว่า "ยืนยัน" เพื่อยืนยันการแทนที่ข้อมูลทั้งหมด');
        $f = isset($_FILES['sql']) ? $_FILES['sql'] : null;
        if (!$f || $f['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) throw new RuntimeException('กรุณาเลือกไฟล์ .sql (หรือ .sql.gz) ขนาดไม่เกิน 4 MB');
        $dump = parse_mysql_dump(import_read_file($f['tmp_name']));
        if (empty($dump['users'])) throw new RuntimeException('ไม่พบข้อมูลผู้ใช้ (users) ในไฟล์ — ไฟล์นี้อาจไม่ใช่ไฟล์สำรองของระบบนี้');
        $actor = current_user()['username'] ?? '';
        $result = import_into_pg($pdo, function ($t) use ($dump) { return isset($dump[$t]) ? $dump[$t] : []; }, true);
        log_activity(null, 'import_sql', 'นำเข้าข้อมูลจากไฟล์ SQL ' . $result['total'] . ' แถว โดย ' . $actor);
        // บัญชีผู้ใช้ถูกแทนที่ทั้งหมด — ให้เข้าสู่ระบบใหม่ด้วยบัญชีจากไฟล์
        destroy_session();
    } catch (Throwable $e) {
        error_log('[parcel2] import_sql: ' . $e->getMessage());
        $error = $e instanceof RuntimeException ? $e->getMessage() : 'นำเข้าไม่สำเร็จ: ' . strtok($e->getMessage(), "\n");
    }
}

if ($result) {
    ?><!DOCTYPE html><html lang="th"><head><meta charset="UTF-8"><title>นำเข้าข้อมูลสำเร็จ</title><?= favicon_tags() ?>
<link rel="stylesheet" href="<?= e(url('assets/css/app.css?v=' . APP_VERSION)) ?>"></head><body>
<div class="login"><div class="login-card"><div class="auth-head"><h1>นำเข้าข้อมูลสำเร็จ</h1></div><div class="auth-body">
<p>นำเข้าทั้งหมด <b><?= number_format($result['total']) ?></b> แถว</p>
<div class="table-wrap"><table><thead><tr><th>ตาราง</th><th class="num">นำเข้า</th><th class="num">ข้าม</th></tr></thead><tbody>
<?php foreach ($result['tables'] as $t => $c): if (!$c[0] && !$c[1]) continue; ?><tr><td><?= e($t) ?></td><td class="num"><?= number_format($c[0]) ?></td><td class="num"><?= $c[1] ?: '-' ?></td></tr><?php endforeach; ?>
</tbody></table></div>
<?php foreach ($result['errors'] as $er): ?><p class="small muted"><?= e($er) ?></p><?php endforeach; ?>
<p>บัญชีผู้ใช้ถูกแทนที่ด้วยข้อมูลจากไฟล์แล้ว กรุณาเข้าสู่ระบบใหม่ด้วยชื่อผู้ใช้และรหัสผ่านเดิมของระบบ</p>
<p><a class="btn btn-primary" href="<?= e(url('login.php')) ?>">ไปหน้าเข้าสู่ระบบ</a></p>
</div></div></div></body></html><?php
    exit;
}

page_header('นำเข้าข้อมูลจากไฟล์ SQL', 'settings');
?>
<?php if ($error): ?><div class="flash flash-error"><?= e($error) ?></div><?php endif; ?>
<form class="card" method="post" enctype="multipart/form-data" style="max-width:720px">
    <?= csrf_field() ?>
    <h3>นำเข้าข้อมูลจากไฟล์สำรอง MySQL</h3>
    <p>ใช้ย้ายข้อมูลจากระบบบน XAMPP (MySQL) ขึ้นฐานข้อมูล Neon รองรับไฟล์ .sql ที่ส่งออกจาก phpMyAdmin, Navicat หรือ mysqldump (หรือ .sql.gz) ขนาดไม่เกิน 4 MB</p>
    <div class="flash flash-error"><b>ข้อมูลปัจจุบันในระบบจะถูกลบและแทนที่ทั้งหมด</b> รวมถึงบัญชีผู้ใช้ — หลังนำเข้าให้เข้าสู่ระบบด้วยบัญชีจากไฟล์ (ไฟล์รูปภาพ/เอกสารแนบไม่ได้อยู่ในไฟล์ SQL)</div>
    <p>ฐานข้อมูลปัจจุบัน: <b><?= is_pg() ? 'Neon / PostgreSQL' : 'MySQL' ?></b></p>
    <label>ไฟล์ SQL <input type="file" name="sql" accept=".sql,.gz" required></label>
    <label>พิมพ์คำว่า <b>ยืนยัน</b> เพื่อดำเนินการ <input type="text" name="confirm" autocomplete="off" required></label>
    <p><button class="btn btn-primary" type="submit" <?= is_pg() ? '' : 'disabled' ?>>นำเข้าและแทนที่ข้อมูล</button>
    <a class="btn" href="<?= e(url('settings.php')) ?>">ยกเลิก</a></p>
</form>
<?php page_footer();
