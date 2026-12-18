<?php
/**
 * การยืนยันตัวตน สิทธิ์การใช้งาน และบันทึกกิจกรรม
 */

/** ผู้ใช้ที่ล็อกอินอยู่ (อ่านจากฐานข้อมูลทุกคำขอ — ถ้าถูกปิดบัญชี/เปลี่ยนสิทธิ์จะมีผลทันที) */
function current_user()
{
    static $user = false;
    if ($user !== false) return $user;
    $user = null;
    if (empty($_SESSION['uid'])) return null;
    $st = db()->prepare('SELECT * FROM users WHERE id = ? AND status = 1');
    $st->execute([(int) $_SESSION['uid']]);
    $user = $st->fetch() ?: null;
    if (!$user) {
        // บัญชีถูกปิดหรือถูกลบ
        destroy_session();
    }
    return $user;
}

function uid()
{
    $u = current_user();
    return $u ? (int) $u['id'] : 0;
}

function has_role(...$roles)
{
    $u = current_user();
    return $u && in_array($u['role'], $roles, true);
}

/** ผู้จัดการทะเบียนครุภัณฑ์ได้ */
function can_manage_assets()
{
    return has_role('admin', 'supply_officer', 'director');
}

/** ผู้จัดการงานพัสดุ (อนุมัติโอน, คณะกรรมการ, ตรวจสอบประจำปี, จัดซื้อ) */
function is_officer()
{
    return has_role('admin', 'supply_officer');
}

/** ผู้ปรับสถานะคำขอซ่อม/ซื้อได้ */
function can_update_requests()
{
    return has_role('admin', 'supply_officer', 'department_head', 'director');
}

function require_login()
{
    no_cache_headers();
    if (current_user()) return;
    if (is_ajax()) {
        json_out(['success' => false, 'message' => 'กรุณาเข้าสู่ระบบใหม่', 'redirect' => url('login.php')], 401);
    }
    $next = $_SERVER['REQUEST_URI'] ?? '';
    redirect('login.php', $next ? ['next' => $next] : []);
}

function require_role(...$roles)
{
    require_login();
    if (!has_role(...$roles)) {
        if (is_ajax()) {
            json_out(['success' => false, 'message' => 'ไม่มีสิทธิ์ใช้งานส่วนนี้'], 403);
        }
        http_response_code(403);
        page_header('ไม่มีสิทธิ์เข้าถึง', '');
        echo '<div class="card"><div class="empty">' . icon('lock') . '<p>บัญชีของคุณไม่มีสิทธิ์ใช้งานหน้านี้</p>'
            . '<a class="btn btn-primary" href="' . e(url('')) . '">กลับหน้าแรก</a></div></div>';
        page_footer();
        exit;
    }
}

function enforce_idle_timeout()
{
    if (empty($_SESSION['uid'])) return;
    $limit = max(5, (int) ($GLOBALS['config']['session_idle_minutes'] ?? 30)) * 60;
    $last = (int) ($_SESSION['last_seen'] ?? 0);
    if ($last && (time() - $last) > $limit) {
        destroy_session();
        start_secure_session();
        flash('warning', 'ออกจากระบบอัตโนมัติ เนื่องจากไม่ได้ใช้งานเกิน ' . ($limit / 60) . ' นาที');
        if (is_ajax()) {
            json_out(['success' => false, 'message' => 'หมดเวลาการใช้งาน กรุณาเข้าสู่ระบบใหม่', 'redirect' => url('login.php')], 401);
        }
        redirect('login.php');
    }
    // ป้องกันการขโมย session ข้ามเบราว์เซอร์
    $fp = hash('sha256', $_SERVER['HTTP_USER_AGENT'] ?? '');
    if (!empty($_SESSION['fp']) && !hash_equals($_SESSION['fp'], $fp)) {
        destroy_session();
        redirect('login.php');
    }
    $_SESSION['last_seen'] = time();
}

function destroy_session()
{
    $_SESSION = [];
    if (ini_get('session.use_cookies') && !headers_sent()) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
    }
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_destroy();
    }
}

function client_ip()
{
    return substr($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0', 0, 45);
}

/** จำนวนวินาทีที่ยังถูกล็อก (0 = ไม่ถูกล็อก) */
function login_locked_seconds($username)
{
    $cfg = $GLOBALS['config'];
    $max = max(3, (int) ($cfg['login_max_attempts'] ?? 5));
    $mins = max(1, (int) ($cfg['login_lock_minutes'] ?? 15));
    $st = db()->prepare("SELECT COUNT(*) AS n, MAX(created_at) AS last_at FROM login_attempts
        WHERE success = 0 AND (username = ? OR ip_address = ?) AND created_at > (NOW() - INTERVAL $mins MINUTE)");
    $st->execute([mb_strtolower($username), client_ip()]);
    $row = $st->fetch();
    if ((int) $row['n'] < $max) return 0;
    $unlock = strtotime($row['last_at']) + $mins * 60;
    return max(0, $unlock - time());
}

function record_login_attempt($username, $success)
{
    $st = db()->prepare('INSERT INTO login_attempts (username, ip_address, success) VALUES (?, ?, ?)');
    $st->execute([mb_strtolower($username), client_ip(), $success ? 1 : 0]);
    if ($success) {
        // ล้างประวัติรหัสผิดของบัญชีนี้
        db()->prepare('DELETE FROM login_attempts WHERE username = ? AND success = 0')->execute([mb_strtolower($username)]);
    }
    if (mt_rand(1, 50) === 1) {
        db()->exec('DELETE FROM login_attempts WHERE created_at < (NOW() - INTERVAL 30 DAY)');
    }
}

/**
 * เข้าสู่ระบบ: คืนค่า [true, null] หรือ [false, 'ข้อความผิดพลาด']
 */
function attempt_login($username, $password)
{
    $username = trim($username);
    if ($username === '' || $password === '') {
        return [false, 'กรุณากรอกชื่อผู้ใช้และรหัสผ่าน'];
    }
    $wait = login_locked_seconds($username);
    if ($wait > 0) {
        return [false, 'ใส่รหัสผ่านผิดหลายครั้ง กรุณารอ ' . ceil($wait / 60) . ' นาทีแล้วลองใหม่'];
    }

    $st = db()->prepare('SELECT * FROM users WHERE username = ? LIMIT 1');
    $st->execute([$username]);
    $user = $st->fetch();

    // เทียบรหัสเสมอ (แม้ไม่พบผู้ใช้) เพื่อไม่ให้เดาได้จากเวลาตอบสนอง
    $hash = $user['password'] ?? password_hash('not-a-real-password', PASSWORD_DEFAULT);
    $ok = password_verify($password, $hash);

    if (!$user || !$ok) {
        record_login_attempt($username, false);
        return [false, 'ชื่อผู้ใช้หรือรหัสผ่านไม่ถูกต้อง'];
    }
    if ((int) $user['status'] !== 1) {
        record_login_attempt($username, false);
        return [false, 'บัญชีนี้ถูกระงับการใช้งาน กรุณาติดต่อผู้ดูแลระบบ'];
    }

    // อัปเกรด hash อัตโนมัติถ้าอัลกอริทึมเก่า
    if (password_needs_rehash($user['password'], PASSWORD_DEFAULT)) {
        db()->prepare('UPDATE users SET password = ? WHERE id = ?')->execute([password_hash($password, PASSWORD_DEFAULT), $user['id']]);
    }

    record_login_attempt($username, true);
    session_regenerate_id(true);
    $_SESSION = [];
    $_SESSION['uid'] = (int) $user['id'];
    $_SESSION['fp'] = hash('sha256', $_SERVER['HTTP_USER_AGENT'] ?? '');
    $_SESSION['last_seen'] = time();
    $_SESSION['_csrf'] = bin2hex(random_bytes(32));
    log_activity((int) $user['id'], 'login', 'เข้าสู่ระบบ');
    return [true, null];
}

function log_activity($userId, $action, $description)
{
    try {
        $st = db()->prepare('INSERT INTO activity_logs (user_id, action, description, ip_address) VALUES (?, ?, ?, ?)');
        $st->execute([$userId ?: null, $action, mb_substr((string) $description, 0, 1000), client_ip()]);
    } catch (Throwable $e) {
        error_log('[parcel2] log_activity: ' . $e->getMessage());
    }
}

function notify($userId, $title, $message, $link = null, $type = 'info')
{
    if (!$userId) return;
    try {
        $st = db()->prepare('INSERT INTO notifications (user_id, title, message, link, type) VALUES (?, ?, ?, ?, ?)');
        $st->execute([(int) $userId, $title, $message, $link, $type]);
    } catch (Throwable $e) {
        error_log('[parcel2] notify: ' . $e->getMessage());
    }
}

/** แจ้งเตือนเจ้าหน้าที่พัสดุ + ผู้ดูแลระบบทุกคน */
function notify_officers($title, $message, $link = null, $type = 'info')
{
    $ids = db()->query("SELECT id FROM users WHERE role IN ('admin','supply_officer') AND status = 1")->fetchAll(PDO::FETCH_COLUMN);
    foreach ($ids as $id) {
        notify($id, $title, $message, $link, $type);
    }
}

function unread_notification_count()
{
    if (!uid()) return 0;
    $st = db()->prepare('SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0');
    $st->execute([uid()]);
    return (int) $st->fetchColumn();
}

/**
 * เงื่อนไข SQL จำกัดครุภัณฑ์ที่ผู้ใช้เห็น (ใช้คู่กับ alias a = assets, h = users ผู้ถือครอง)
 */
function asset_scope()
{
    $u = current_user();
    if (!$u) return ['1=0', []];
    if (in_array($u['role'], ['admin', 'supply_officer', 'director'], true)) {
        return ['1=1', []];
    }
    $dept = trim((string) $u['department']);
    if ($u['role'] === 'department_head' && $dept !== '') {
        return ['(h.department = ? OR a.location LIKE ?)', [$dept, '%' . $dept . '%']];
    }
    return ['a.holder_id = ?', [(int) $u['id']]];
}

function can_view_asset($assetId)
{
    list($w, $p) = asset_scope();
    $st = db()->prepare("SELECT COUNT(*) FROM assets a LEFT JOIN users h ON h.id = a.holder_id WHERE a.id = ? AND $w");
    $st->execute(array_merge([(int) $assetId], $p));
    return (int) $st->fetchColumn() > 0;
}
