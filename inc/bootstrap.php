<?php
/**
 * จุดเริ่มต้นของทุกหน้า: โหลดค่าตั้ง, ฐานข้อมูล, session, ความปลอดภัย
 */
define('APP_ROOT', dirname(__DIR__));
define('APP_VERSION', '2.1.0');
define('APP_NAME_DEFAULT', 'ระบบบริหารจัดการครุภัณฑ์');

require_once __DIR__ . '/env.php';
$GLOBALS['config'] = require APP_ROOT . '/config.php';
// ค่าเฉพาะเครื่อง/รหัสผ่านจริง ให้ใส่ใน config.local.php (ไม่ถูกนำขึ้น git)
if (is_file(APP_ROOT . '/config.local.php')) {
    $GLOBALS['config'] = array_replace_recursive($GLOBALS['config'], (array) require APP_ROOT . '/config.local.php');
}
$config = $GLOBALS['config'];

date_default_timezone_set('Asia/Bangkok');
mb_internal_encoding('UTF-8');

// ---------- ข้อผิดพลาด: ไม่แสดงรายละเอียดให้ผู้ใช้เห็น ----------
error_reporting(E_ALL);
ini_set('display_errors', !empty($config['debug']) ? '1' : '0');
ini_set('log_errors', '1');
if (is_dir(APP_ROOT . '/storage') && is_writable(APP_ROOT . '/storage')) {
    ini_set('error_log', APP_ROOT . '/storage/php-error.log');
}

require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/icons.php';
require_once __DIR__ . '/layout.php';
require_once __DIR__ . '/telegram.php';

set_exception_handler(function ($e) {
    error_log('[parcel2] ' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    if (!headers_sent()) {
        http_response_code(500);
    }
    if (is_ajax()) {
        if (!headers_sent()) header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'message' => 'เกิดข้อผิดพลาดในระบบ กรุณาลองใหม่อีกครั้ง']);
        exit;
    }
    $detail = !empty($GLOBALS['config']['debug']) ? '<pre style="white-space:pre-wrap">' . e($e->getMessage()) . '</pre>' : '';
    echo '<!DOCTYPE html><html lang="th"><head><meta charset="UTF-8"><title>เกิดข้อผิดพลาด</title>'
        . favicon_tags() . '<link rel="stylesheet" href="' . e(url('assets/css/app.css')) . '"></head><body>'
        . '<div class="login"><div class="login-card"><div class="auth-head"><h1>เกิดข้อผิดพลาดในระบบ</h1></div>'
        . '<div class="auth-body"><p>ขออภัย ระบบไม่สามารถทำรายการนี้ได้ในขณะนี้ กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ</p>' . $detail
        . '<p><a class="btn btn-primary" href="' . e(url('')) . '">กลับหน้าแรก</a></p></div></div></div></body></html>';
    exit;
});

// ---------- Security headers ----------
send_security_headers();

// ---------- Session ที่ปลอดภัย ----------
start_secure_session();

// ---------- ฐานข้อมูล ----------
$pdo = db();
run_migrations($pdo);

// ---------- ตรวจ CSRF ทุกคำขอแบบ POST ----------
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    verify_csrf_or_die();
}

// ---------- หมดเวลาเมื่อไม่ได้ใช้งาน ----------
enforce_idle_timeout();
