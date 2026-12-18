<?php
/**
 * ออกจากระบบ — รับเฉพาะ POST ที่มี CSRF token (ตรวจใน bootstrap) แล้วกลับหน้าแรกของระบบ
 */
require __DIR__ . '/inc/bootstrap.php';
no_cache_headers();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect(current_user() ? 'index.php' : 'login.php');
}
if (current_user()) {
    log_activity(uid(), 'logout', 'ออกจากระบบ');
}
destroy_session();
start_secure_session();
flash('success', 'ออกจากระบบเรียบร้อยแล้ว');
redirect('login.php');
