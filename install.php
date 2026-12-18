<?php
/**
 * ติดตั้งครั้งแรก: สร้างผู้ดูแลระบบคนแรก
 * เปิดได้เฉพาะตอนที่ฐานข้อมูลยังไม่มีผู้ใช้เลย (เช่น Neon ที่เพิ่งสร้างใหม่และยังไม่ได้ย้ายข้อมูล)
 */
require __DIR__ . '/inc/bootstrap.php';
no_cache_headers();

$hasUsers = (int) db()->query('SELECT COUNT(*) FROM users')->fetchColumn() > 0;
if ($hasUsers) {
    redirect('login.php');
}

$error = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = post('username');
    $name = mb_substr(post('full_name'), 0, 150);
    $pass = (string) ($_POST['password'] ?? '');
    if (!preg_match('/^[A-Za-z0-9._-]{3,50}$/', $username)) $error = 'ชื่อผู้ใช้ต้องเป็นภาษาอังกฤษ/ตัวเลข 3-50 ตัวอักษร';
    elseif ($name === '') $error = 'กรุณากรอกชื่อ-สกุล';
    elseif (strlen($pass) < 8 || !preg_match('/[A-Za-z]/', $pass) || !preg_match('/\d/', $pass)) $error = 'รหัสผ่านอย่างน้อย 8 ตัว มีทั้งตัวอักษรและตัวเลข';
    elseif ($pass !== (string) ($_POST['password2'] ?? '')) $error = 'ยืนยันรหัสผ่านไม่ตรงกัน';
    if (!$error) {
        db()->prepare("INSERT INTO users (username, password, full_name, role, status) VALUES (?, ?, ?, 'admin', 1)")
            ->execute([$username, password_hash($pass, PASSWORD_DEFAULT), $name]);
        log_activity((int) db()->lastInsertId(), 'install', 'ติดตั้งระบบและสร้างผู้ดูแลระบบคนแรก');
        flash('success', 'สร้างผู้ดูแลระบบเรียบร้อย กรุณาเข้าสู่ระบบ');
        redirect('login.php');
    }
}
?>
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>ติดตั้งระบบ | <?= e(app_name()) ?></title>
    <?= favicon_tags() ?>
    <link rel="stylesheet" href="<?= e(url('assets/css/app.css?v=' . APP_VERSION)) ?>">
    <script src="<?= e(url('assets/js/app.js?v=' . APP_VERSION)) ?>" defer></script>
</head>
<body>
<div class="login">
    <div class="login-card">
        <div class="auth-head">
            <img class="login-logo" src="<?= e(logo_url()) ?>" alt="">
            <h1>ติดตั้งระบบครั้งแรก</h1>
            <span class="auth-en">First-time setup</span>
            <p>ฐานข้อมูล: <?= is_pg() ? 'Neon (PostgreSQL)' : 'MySQL' ?></p>
        </div>
        <div class="auth-body">
            <?php if ($error): ?><div class="flash flash-error"><?= icon('alert') ?><span><?= e($error) ?></span></div><?php endif; ?>
            <p class="small muted" style="margin-top:0">ยังไม่มีผู้ใช้ในฐานข้อมูล กรุณาสร้างบัญชีผู้ดูแลระบบคนแรก (หน้านี้จะปิดอัตโนมัติเมื่อมีผู้ใช้แล้ว)<br>ถ้าต้องการย้ายข้อมูลจาก MySQL เดิม ให้ใช้สคริปต์ <code>tools/migrate_to_neon.php</code> แทน</p>
            <form method="post" autocomplete="off">
                <?= csrf_field() ?>
                <label>ชื่อผู้ใช้ (ภาษาอังกฤษ)<input name="username" required maxlength="50" value="<?= e(post('username')) ?>"></label>
                <label>ชื่อ-สกุล<input name="full_name" required maxlength="150" value="<?= e(post('full_name')) ?>"></label>
                <label>รหัสผ่าน<input type="password" name="password" required minlength="8" autocomplete="new-password"></label>
                <label>ยืนยันรหัสผ่าน<input type="password" name="password2" required minlength="8" autocomplete="new-password"></label>
                <button type="submit" class="btn btn-primary btn-block"><?= icon('check') ?> สร้างผู้ดูแลระบบ</button>
            </form>
        </div>
        <div class="auth-foot"><div class="auth-ver">เวอร์ชัน <?= e(APP_VERSION) ?></div></div>
    </div>
</div>
</body>
</html>
