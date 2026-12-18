<?php
/**
 * ฟังก์ชันช่วยเหลือทั่วไป
 */

/** Escape ข้อความก่อนแสดงผลใน HTML ทุกครั้ง */
function e($value)
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** path ของระบบบนเว็บ เช่น "/parcel2" */
function base_path()
{
    static $base = null;
    if ($base !== null) return $base;

    if (env_val('VERCEL')) return $base = ''; // Vercel: ระบบอยู่ที่รากโดเมน
    $cfg = trim((string) ($GLOBALS['config']['base_url'] ?? ''));
    if ($cfg !== '') {
        return $base = rtrim($cfg, '/');
    }
    $docRoot = realpath($_SERVER['DOCUMENT_ROOT'] ?? '') ?: '';
    $appRoot = realpath(APP_ROOT) ?: APP_ROOT;
    $docRoot = str_replace('\\', '/', $docRoot);
    $appRoot = str_replace('\\', '/', $appRoot);
    if ($docRoot !== '' && strpos($appRoot, $docRoot) === 0) {
        $base = substr($appRoot, strlen($docRoot));
    } else {
        $base = '/' . basename($appRoot);
    }
    $base = trim($base, '/');
    return $base = ($base === '') ? '' : '/' . $base;
}

/** สร้าง URL ภายในระบบ */
function url($path = '', array $query = [])
{
    $u = base_path() . '/' . ltrim($path, '/');
    if ($query) {
        $u .= (strpos($u, '?') === false ? '?' : '&') . http_build_query($query);
    }
    return $u;
}

function redirect($path, array $query = [])
{
    header('Location: ' . url($path, $query));
    exit;
}

function is_ajax()
{
    return (strtolower($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'xmlhttprequest')
        || (strpos($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json') !== false);
}

function json_out(array $data, $status = 200)
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

// ---------------------------------------------------------------------
// ข้อความแจ้งผล (flash) แสดงครั้งเดียวหลัง redirect
// ---------------------------------------------------------------------
function flash($type, $message)
{
    $_SESSION['_flash'][] = ['type' => $type, 'message' => $message];
}

function take_flashes()
{
    $f = $_SESSION['_flash'] ?? [];
    unset($_SESSION['_flash']);
    return $f;
}

// ---------------------------------------------------------------------
// Security headers + Session
// ---------------------------------------------------------------------
function is_https()
{
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['SERVER_PORT'] ?? '') == 443)
        || (strtolower($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
}

function send_security_headers()
{
    if (headers_sent()) return;
    header_remove('X-Powered-By');
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: same-origin');
    header('Permissions-Policy: geolocation=(), microphone=(), camera=(self)');
    header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob:; font-src 'self'; connect-src 'self'; frame-ancestors 'none'; form-action 'self'; base-uri 'self'; object-src 'none'");
    if (is_https()) {
        header('Strict-Transport-Security: max-age=31536000');
    }
}

function start_secure_session()
{
    if (session_status() === PHP_SESSION_ACTIVE) return;
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.cookie_httponly', '1');
    session_name('PARCEL2SID');
    $params = [
        'lifetime' => 0,
        'path'     => (base_path() ?: '') . '/',
        'secure'   => is_https(),
        'httponly' => true,
        'samesite' => 'Lax',
    ];
    if (PHP_VERSION_ID >= 70300) {
        session_set_cookie_params($params);
    } else {
        session_set_cookie_params(0, $params['path'] . '; samesite=Lax', '', $params['secure'], true);
    }
    if (session_uses_db()) {
        require_once __DIR__ . '/session_db.php';
        session_set_save_handler(new DbSessionHandler(), true);
    }
    session_start();
}

/** เก็บ session ในฐานข้อมูล (จำเป็นบน Vercel ที่แต่ละคำขออาจรันคนละเครื่อง) */
function session_uses_db()
{
    $h = env_val('SESSION_HANDLER') ?: ($GLOBALS['config']['session_handler'] ?? '');
    if ($h === '') $h = env_val('VERCEL') ? 'db' : 'file';
    return $h === 'db';
}

function no_cache_headers()
{
    if (headers_sent()) return;
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
    header('Expires: 0');
}

// ---------------------------------------------------------------------
// CSRF
// ---------------------------------------------------------------------
function csrf_token()
{
    if (empty($_SESSION['_csrf'])) {
        $_SESSION['_csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['_csrf'];
}

function csrf_field()
{
    return '<input type="hidden" name="_csrf" value="' . e(csrf_token()) . '">';
}

function verify_csrf_or_die()
{
    $sent = $_POST['_csrf'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    $ok = !empty($_SESSION['_csrf']) && is_string($sent) && hash_equals($_SESSION['_csrf'], $sent);
    if ($ok) return;

    if (is_ajax()) {
        json_out(['success' => false, 'message' => 'หน้าเว็บหมดอายุ กรุณารีเฟรชหน้าแล้วลองใหม่'], 419);
    }
    http_response_code(419);
    flash('error', 'หน้าเว็บหมดอายุ กรุณาลองทำรายการอีกครั้ง');
    $back = $_SERVER['HTTP_REFERER'] ?? '';
    $host = $_SERVER['HTTP_HOST'] ?? '';
    if ($back && parse_url($back, PHP_URL_HOST) === $host) {
        header('Location: ' . $back);
    } else {
        header('Location: ' . url(''));
    }
    exit;
}

// ---------------------------------------------------------------------
// รับค่าจากฟอร์ม
// ---------------------------------------------------------------------
function post($key, $default = '')
{
    $v = $_POST[$key] ?? $default;
    return is_string($v) ? trim($v) : $v;
}

function get($key, $default = '')
{
    $v = $_GET[$key] ?? $default;
    return is_string($v) ? trim($v) : $v;
}

function int_or_null($v)
{
    if ($v === null || $v === '') return null;
    return filter_var($v, FILTER_VALIDATE_INT) !== false ? (int) $v : null;
}

function date_or_null($v)
{
    $v = trim((string) $v);
    if ($v === '') return null;
    $d = DateTime::createFromFormat('Y-m-d', $v);
    return ($d && $d->format('Y-m-d') === $v) ? $v : null;
}

function money_or_zero($v)
{
    $v = str_replace([',', ' '], '', (string) $v);
    return is_numeric($v) ? round((float) $v, 2) : 0.0;
}

// ---------------------------------------------------------------------
// การแสดงผล
// ---------------------------------------------------------------------
function thai_date($date, $withTime = false)
{
    if (empty($date) || strpos((string) $date, '0000-00-00') === 0) return '-';
    $ts = strtotime((string) $date);
    if (!$ts) return '-';
    $m = ['', 'ม.ค.', 'ก.พ.', 'มี.ค.', 'เม.ย.', 'พ.ค.', 'มิ.ย.', 'ก.ค.', 'ส.ค.', 'ก.ย.', 'ต.ค.', 'พ.ย.', 'ธ.ค.'];
    $s = (int) date('j', $ts) . ' ' . $m[(int) date('n', $ts)] . ' ' . ((int) date('Y', $ts) + 543);
    if ($withTime) $s .= ' ' . date('H:i', $ts) . ' น.';
    return $s;
}

function thai_date_full($date)
{
    if (empty($date)) return '';
    $ts = strtotime((string) $date);
    $m = ['', 'มกราคม', 'กุมภาพันธ์', 'มีนาคม', 'เมษายน', 'พฤษภาคม', 'มิถุนายน', 'กรกฎาคม', 'สิงหาคม', 'กันยายน', 'ตุลาคม', 'พฤศจิกายน', 'ธันวาคม'];
    return (int) date('j', $ts) . ' ' . $m[(int) date('n', $ts)] . ' ' . ((int) date('Y', $ts) + 543);
}

function money($n)
{
    return number_format((float) $n, 2);
}

/** ปีงบประมาณปัจจุบัน (พ.ศ.) เริ่ม 1 ต.ค. */
function current_fiscal_year()
{
    $y = (int) date('Y') + 543;
    return ((int) date('n') >= 10) ? $y + 1 : $y;
}

function badge($text, $class = 'b-staff')
{
    return '<span class="badge ' . e($class) . '">' . e($text) . '</span>';
}

/** ตัวเลือกสถานะต่าง ๆ: [ค่า => [ข้อความ, class ของป้าย]] */
function asset_statuses()
{
    return [
        'active'      => ['ใช้งานปกติ', 'b-ok'],
        'damaged'     => ['ชำรุด/ส่งซ่อม', 'b-warn'],
        'lost'        => ['สูญหาย', 'b-bad'],
        'retired'     => ['จำหน่ายแล้ว', 'b-muted'],
        'transferred' => ['โอนออกแล้ว', 'b-muted'],
    ];
}

function request_statuses()
{
    return [
        'pending'     => ['รอตรวจสอบ', 'b-warn'],
        'in_progress' => ['กำลังดำเนินการ', 'b-info'],
        'approved'    => ['อนุมัติแล้ว', 'b-info'],
        'completed'   => ['เสร็จสิ้น', 'b-ok'],
        'rejected'    => ['ไม่อนุมัติ/ยกเลิก', 'b-bad'],
    ];
}

function transfer_statuses()
{
    return [
        'pending'   => ['รออนุมัติ', 'b-warn'],
        'approved'  => ['อนุมัติแล้ว', 'b-ok'],
        'rejected'  => ['ไม่อนุมัติ', 'b-bad'],
        'completed' => ['เสร็จสิ้น', 'b-ok'],
    ];
}

function transfer_types()
{
    return [
        'user'   => 'โอนให้ผู้ใช้อื่น',
        'supply' => 'คืนพัสดุ / ย้ายที่ตั้ง',
        'it'     => 'ส่งซ่อม (IT)',
    ];
}

function procurement_types()
{
    return [
        'repair' => 'ขออนุมัติซ่อม',
        'credit' => 'ขอซื้อ (เครดิต)',
        'cash'   => 'ขอซื้อ (เงินสด)',
    ];
}

function procurement_statuses()
{
    return [
        'draft'     => ['ร่าง', 'b-muted'],
        'pending'   => ['รอดำเนินการ', 'b-warn'],
        'approved'  => ['อนุมัติแล้ว', 'b-info'],
        'completed' => ['เสร็จสิ้น', 'b-ok'],
        'cancelled' => ['ยกเลิก', 'b-bad'],
    ];
}

function inspection_item_statuses()
{
    return [
        'pending'      => ['ยังไม่ตรวจ', 'b-muted'],
        'normal'       => ['ปกติ', 'b-ok'],
        'damaged'      => ['ชำรุด', 'b-warn'],
        'deteriorated' => ['เสื่อมสภาพ', 'b-warn'],
        'not_found'    => ['ไม่พบ', 'b-bad'],
    ];
}

function inspection_project_statuses()
{
    return [
        'draft'       => ['ร่าง', 'b-muted'],
        'in_progress' => ['กำลังตรวจสอบ', 'b-info'],
        'completed'   => ['เสร็จสิ้น', 'b-ok'],
        'cancelled'   => ['ยกเลิก', 'b-bad'],
    ];
}

function committee_roles()
{
    return [
        'chairman'  => 'ประธานกรรมการ',
        'member'    => 'กรรมการ',
        'secretary' => 'กรรมการและเลขานุการ',
    ];
}

function status_badge(array $map, $value)
{
    $item = $map[$value] ?? [$value ?: '-', 'b-muted'];
    return badge($item[0], $item[1]);
}

function role_labels()
{
    return [
        'admin'           => 'ผู้ดูแลระบบ',
        'supply_officer'  => 'เจ้าหน้าที่พัสดุ',
        'department_head' => 'หัวหน้าส่วน',
        'director'        => 'ผู้อำนวยการ',
        'user'            => 'ผู้ใช้งานทั่วไป',
    ];
}

function role_label($role)
{
    return role_labels()[$role] ?? $role;
}

/** สร้าง <option> */
function options(array $items, $selected = null, $placeholder = null)
{
    $h = $placeholder !== null ? '<option value="">' . e($placeholder) . '</option>' : '';
    foreach ($items as $value => $label) {
        $sel = ((string) $value === (string) $selected) ? ' selected' : '';
        $h .= '<option value="' . e($value) . '"' . $sel . '>' . e($label) . '</option>';
    }
    return $h;
}

/** แบ่งหน้า: คืน [offset, limit, page, pages] */
function paginate($total, $perPage = 25)
{
    $pages = max(1, (int) ceil($total / $perPage));
    $page = min($pages, max(1, (int) get('page', 1)));
    return [($page - 1) * $perPage, $perPage, $page, $pages];
}

function pager_html($page, $pages, $total)
{
    if ($pages <= 1) {
        return '<div class="pager">ทั้งหมด ' . number_format($total) . ' รายการ</div>';
    }
    $q = $_GET;
    $link = function ($p, $label, $disabled = false, $active = false) use ($q) {
        $q['page'] = $p;
        if ($disabled) return '<span class="btn btn-sm" aria-disabled="true">' . $label . '</span>';
        $cls = $active ? 'btn btn-sm btn-primary' : 'btn btn-sm';
        return '<a class="' . $cls . '" href="?' . e(http_build_query($q)) . '">' . $label . '</a>';
    };
    $h = '<div class="pager"><span>ทั้งหมด ' . number_format($total) . ' รายการ</span><span class="spacer"></span>';
    $h .= $link($page - 1, '‹ ก่อนหน้า', $page <= 1);
    $start = max(1, $page - 2);
    $end = min($pages, $page + 2);
    for ($p = $start; $p <= $end; $p++) {
        $h .= $link($p, (string) $p, false, $p === $page);
    }
    $h .= $link($page + 1, 'ถัดไป ›', $page >= $pages);
    return $h . '</div>';
}

/** ค่าตั้งระบบจากตาราง system_settings */
function settings($key = null)
{
    static $s = null;
    if ($s === null) {
        try {
            $s = db()->query('SELECT * FROM system_settings WHERE id = 1')->fetch() ?: [];
        } catch (Throwable $e) {
            $s = [];
        }
    }
    if ($key === null) return $s;
    return $s[$key] ?? null;
}

function app_name()
{
    return settings('org_name') ?: APP_NAME_DEFAULT;
}

function app_name_en()
{
    return settings('org_name_en') ?: 'Asset Management System';
}

function agency_name()
{
    return settings('agency_name') ?: '';
}

/** URL ของโลโก้ (เก็บใน assets/img หรือ uploads) */
function logo_url()
{
    $p = settings('logo_path');
    if ($p && strpos($p, 'uploads/') === 0) {
        return url('file.php', ['f' => $p]);
    }
    if ($p && is_file(APP_ROOT . '/' . $p)) {
        return url($p);
    }
    return url('assets/img/logo.png?v=' . APP_VERSION);
}

/** แท็ก favicon สำหรับทุกหน้า */
function favicon_tags()
{
    $v = '?v=' . APP_VERSION;
    return '<link rel="icon" href="' . e(url('assets/img/favicon.ico' . $v)) . '" sizes="any">'
        . '<link rel="icon" type="image/png" href="' . e(url('assets/img/favicon.png' . $v)) . '">'
        . '<link rel="apple-touch-icon" href="' . e(url('assets/img/apple-touch-icon.png' . $v)) . '">';
}

/** URL สำหรับเปิดไฟล์ที่อัปโหลด (ผ่าน file.php เพื่อตรวจสิทธิ์) */
function file_url($path)
{
    return $path ? url('file.php', ['f' => $path]) : '';
}
