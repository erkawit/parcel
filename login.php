<?php
require __DIR__ . '/inc/bootstrap.php';
no_cache_headers();

if (current_user()) {
    redirect('index.php');
}
// ฐานข้อมูลใหม่ที่ยังไม่มีผู้ใช้ → ไปหน้าติดตั้ง
if ((int) db()->query('SELECT COUNT(*) FROM users')->fetchColumn() === 0) {
    redirect('install.php');
}

$error = null;
$username = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = post('username');
    list($ok, $error) = attempt_login($username, (string) ($_POST['password'] ?? ''));
    if ($ok) {
        // ไปหน้าที่ตั้งใจเปิดไว้ (เฉพาะหน้าภายในระบบเท่านั้น)
        $next = (string) ($_POST['next'] ?? '');
        $base = base_path() . '/';
        if ($next !== '' && strpos($next, $base) === 0 && strpos($next, '//') === false && strpos($next, 'logout') === false) {
            header('Location: ' . $next);
            exit;
        }
        redirect('index.php');
    }
}
$flashes = take_flashes();
?>
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>เข้าสู่ระบบ | <?= e(app_name()) ?></title>
    <?= favicon_tags() ?>
    <link rel="stylesheet" href="<?= e(url('assets/css/app.css?v=' . APP_VERSION)) ?>">
    <script src="<?= e(url('assets/js/app.js?v=' . APP_VERSION)) ?>" defer></script>
</head>
<body>
<div class="login">
    <div class="login-card">
        <div class="auth-head">
            <img class="login-logo" src="<?= e(logo_url()) ?>" alt="">
            <h1><?= e(app_name()) ?></h1>
            <span class="auth-en"><?= e(app_name_en()) ?></span>
            <?php if (agency_name()): ?><p><?= e(agency_name()) ?></p><?php endif; ?>
        </div>
        <div class="auth-body">
            <?php foreach ($flashes as $f): ?>
                <div class="flash flash-<?= e($f['type']) ?>"><?= icon('info') ?><span><?= e($f['message']) ?></span></div>
            <?php endforeach; ?>
            <?php if ($error): ?>
                <div class="flash flash-error" role="alert"><?= icon('alert') ?><span><?= e($error) ?></span></div>
            <?php endif; ?>
            <form method="post" autocomplete="on">
                <?= csrf_field() ?>
                <input type="hidden" name="next" value="<?= e($_POST['next'] ?? get('next')) ?>">
                <label>ชื่อผู้ใช้
                    <input type="text" name="username" value="<?= e($username) ?>" required autofocus autocomplete="username" maxlength="50">
                </label>
                <label class="pw-wrap">รหัสผ่าน
                    <input type="password" name="password" required autocomplete="current-password" maxlength="200">
                    <button type="button" class="pw-toggle" title="แสดง/ซ่อนรหัสผ่าน" aria-label="แสดงรหัสผ่าน"><?= icon('eye') ?></button>
                </label>
                <button type="submit" class="btn btn-primary btn-block"><?= icon('lock') ?> เข้าสู่ระบบ</button>
            </form>
        </div>
        <div class="auth-foot">
            ลืมรหัสผ่าน? กรุณาติดต่อผู้ดูแลระบบ<br>
            <a href="<?= e(url('tracking/')) ?>"><?= icon('search') ?> ติดตามสถานะแจ้งซ่อม/ขอซื้อ</a>
            <div class="auth-ver">เวอร์ชัน <?= e(APP_VERSION) ?></div>
        </div>
    </div>
</div>
</body>
</html>
