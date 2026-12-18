<?php
require __DIR__ . '/inc/bootstrap.php';
require_role('admin');
$pdo = db();

function random_password($len = 10)
{
    $chars = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnpqrstuvwxyz23456789';
    $s = '';
    for ($i = 0; $i < $len; $i++) $s .= $chars[random_int(0, strlen($chars) - 1)];
    return $s;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = post('action');
    $id = int_or_null(post('id'));

    if ($action === 'save') {
        $data = [
            'full_name' => mb_substr(post('full_name'), 0, 150),
            'email' => mb_substr(post('email'), 0, 100),
            'phone' => mb_substr(post('phone'), 0, 20),
            'department' => mb_substr(post('department'), 0, 100),
            'position' => mb_substr(post('position'), 0, 100),
            'position_level' => mb_substr(post('position_level'), 0, 100),
            'role' => array_key_exists(post('role'), role_labels()) ? post('role') : 'user',
        ];
        $err = null;
        if ($data['full_name'] === '') $err = 'กรุณากรอกชื่อ-สกุล';
        if ($data['email'] !== '' && !filter_var($data['email'], FILTER_VALIDATE_EMAIL)) $err = 'รูปแบบอีเมลไม่ถูกต้อง';
        if ($id && $id === uid() && $data['role'] !== 'admin') $err = 'ไม่สามารถลดสิทธิ์ผู้ดูแลระบบของตัวเองได้';

        if (!$id && !$err) {
            $username = post('username');
            $password = (string) ($_POST['password'] ?? '');
            if (!preg_match('/^[A-Za-z0-9._-]{3,50}$/', $username)) $err = 'ชื่อผู้ใช้ต้องเป็นภาษาอังกฤษ/ตัวเลข 3-50 ตัวอักษร';
            elseif (strlen($password) < 8) $err = 'รหัสผ่านต้องมีอย่างน้อย 8 ตัวอักษร';
            else {
                $c = $pdo->prepare('SELECT COUNT(*) FROM users WHERE username = ?');
                $c->execute([$username]);
                if ($c->fetchColumn()) $err = 'ชื่อผู้ใช้นี้มีอยู่แล้ว';
            }
        }
        if ($err) {
            flash('error', $err);
            redirect('users.php', array_filter(['q' => post('q')]));
        }
        $nul = function ($v) { return $v === '' ? null : $v; };
        if ($id) {
            $pdo->prepare('UPDATE users SET full_name=?, email=?, phone=?, department=?, position=?, position_level=?, role=? WHERE id=?')
                ->execute([$data['full_name'], $nul($data['email']), $nul($data['phone']), $nul($data['department']), $nul($data['position']), $nul($data['position_level']), $data['role'], $id]);
            log_activity(uid(), 'user_update', "แก้ไขผู้ใช้ {$data['full_name']}");
            flash('success', 'บันทึกข้อมูลผู้ใช้แล้ว');
        } else {
            $pdo->prepare('INSERT INTO users (username, password, full_name, email, phone, department, position, position_level, role) VALUES (?,?,?,?,?,?,?,?,?)')
                ->execute([post('username'), password_hash((string) $_POST['password'], PASSWORD_DEFAULT), $data['full_name'], $nul($data['email']), $nul($data['phone']),
                    $nul($data['department']), $nul($data['position']), $nul($data['position_level']), $data['role']]);
            log_activity(uid(), 'user_create', "เพิ่มผู้ใช้ {$data['full_name']} (" . post('username') . ')');
            flash('success', 'เพิ่มผู้ใช้แล้ว');
        }
        redirect('users.php', array_filter(['q' => post('q')]));
    }

    if ($action === 'toggle' && $id) {
        if ($id === uid()) {
            flash('error', 'ไม่สามารถระงับบัญชีของตัวเองได้');
        } else {
            $pdo->prepare('UPDATE users SET status = 1 - status WHERE id = ?')->execute([$id]);
            log_activity(uid(), 'user_status', "เปลี่ยนสถานะผู้ใช้ ID $id");
            flash('success', 'เปลี่ยนสถานะบัญชีแล้ว');
        }
        redirect('users.php', array_filter(['q' => post('q')]));
    }

    if ($action === 'reset' && $id) {
        $new = random_password();
        $pdo->prepare('UPDATE users SET password = ? WHERE id = ?')->execute([password_hash($new, PASSWORD_DEFAULT), $id]);
        $pdo->prepare('DELETE FROM login_attempts WHERE username = (SELECT LOWER(username) FROM users WHERE id = ?)')->execute([$id]);
        $n = $pdo->prepare('SELECT full_name FROM users WHERE id = ?');
        $n->execute([$id]);
        log_activity(uid(), 'user_reset_password', "รีเซ็ตรหัสผ่าน ID $id");
        flash('success', 'รีเซ็ตรหัสผ่านของ ' . $n->fetchColumn() . " แล้ว — รหัสผ่านใหม่: $new (แจ้งผู้ใช้ให้เปลี่ยนหลังเข้าสู่ระบบ)");
        redirect('users.php', array_filter(['q' => post('q')]));
    }
}

$q = mb_substr(get('q'), 0, 100);
$role = get('role');
$where = ['1=1'];
$params = [];
if ($q !== '') { $where[] = '(username LIKE ? OR full_name LIKE ? OR department LIKE ? OR position LIKE ?)'; array_push($params, "%$q%", "%$q%", "%$q%", "%$q%"); }
if (array_key_exists($role, role_labels())) { $where[] = 'role = ?'; $params[] = $role; }
$ws = implode(' AND ', $where);
$st = $pdo->prepare("SELECT COUNT(*) FROM users WHERE $ws");
$st->execute($params);
$total = (int) $st->fetchColumn();
list($offset, $limit, $page, $pages) = paginate($total, 25);
$st = $pdo->prepare("SELECT u.*, (SELECT COUNT(*) FROM assets a WHERE a.holder_id = u.id) AS asset_count FROM users u WHERE $ws ORDER BY u.status DESC, u.full_name LIMIT $limit OFFSET $offset");
$st->execute($params);
$rows = $st->fetchAll();

$suggest = function ($sql) use ($pdo) {
    try { return $pdo->query($sql)->fetchAll(PDO::FETCH_COLUMN); } catch (Throwable $e) { return []; }
};
$depts = array_unique(array_merge($suggest("SELECT part_name FROM authen_part"), $suggest("SELECT DISTINCT department FROM users WHERE department <> ''")));
$positions = array_unique(array_merge($suggest("SELECT position FROM authen_position"), $suggest("SELECT DISTINCT position FROM users WHERE position <> ''")));
$levels = array_unique(array_merge($suggest("SELECT level_position FROM authen_l_position"), $suggest("SELECT DISTINCT position_level FROM users WHERE position_level <> ''")));
sort($depts); sort($positions); sort($levels);

page_header('ผู้ใช้งาน', 'users');
?>
<div class="page-actions">
    <button class="btn btn-primary" type="button" data-open="dlg-user" data-title="เพิ่มผู้ใช้ใหม่" data-fill='{"id":"","full_name":"","email":"","phone":"","department":"","position":"","position_level":"","role":"user"}'><?= icon('plus') ?> เพิ่มผู้ใช้</button>
</div>
<div class="card">
    <form class="toolbar" method="get">
        <label class="grow">ค้นหา<input type="search" name="q" value="<?= e($q) ?>" placeholder="ชื่อผู้ใช้, ชื่อ-สกุล, ห้อง/แผนก, ตำแหน่ง"></label>
        <label>สิทธิ์<select name="role" data-autosubmit><?= options(role_labels(), $role, 'ทั้งหมด') ?></select></label>
        <button class="btn btn-primary" type="submit"><?= icon('search') ?></button>
    </form>
    <div class="table-wrap"><table>
        <thead><tr><th>ชื่อ-สกุล</th><th>ชื่อผู้ใช้</th><th class="hide-sm">ห้อง/แผนก · ตำแหน่ง</th><th>สิทธิ์</th><th class="num hide-sm">ครุภัณฑ์</th><th>สถานะ</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($rows as $r): ?>
            <tr>
                <td><b><?= e($r['full_name']) ?></b><span class="sub"><?= e($r['email'] ?: '') ?> <?= e($r['phone'] ?: '') ?></span></td>
                <td><?= e($r['username']) ?></td>
                <td class="hide-sm"><?= e($r['department'] ?: '-') ?><span class="sub"><?= e(trim($r['position'] . ' ' . $r['position_level'])) ?></span></td>
                <td><?= badge(role_label($r['role']), $r['role'] === 'admin' ? 'b-admin' : 'b-staff') ?></td>
                <td class="num hide-sm"><?= (int) $r['asset_count'] ?></td>
                <td><?= (int) $r['status'] === 1 ? badge('ใช้งาน', 'b-ok') : badge('ระงับ', 'b-bad') ?></td>
                <td class="actions">
                    <button class="btn btn-sm" type="button" data-open="dlg-user" data-title="แก้ไขผู้ใช้: <?= e($r['username']) ?>"
                        data-fill='<?= e(json_encode(['id' => (int) $r['id'], 'full_name' => $r['full_name'], 'email' => $r['email'], 'phone' => $r['phone'], 'department' => $r['department'], 'position' => $r['position'], 'position_level' => $r['position_level'], 'role' => $r['role']], JSON_UNESCAPED_UNICODE)) ?>'><?= icon('edit') ?></button>
                    <form method="post" data-confirm="รีเซ็ตรหัสผ่านของ <?= e($r['full_name']) ?>? ระบบจะสร้างรหัสผ่านใหม่ให้"><?= csrf_field() ?>
                        <input type="hidden" name="action" value="reset"><input type="hidden" name="id" value="<?= (int) $r['id'] ?>"><input type="hidden" name="q" value="<?= e($q) ?>">
                        <button class="btn btn-sm" type="submit" title="รีเซ็ตรหัสผ่าน"><?= icon('key') ?></button></form>
                    <?php if ((int) $r['id'] !== uid()): ?>
                    <form method="post" data-confirm="<?= (int) $r['status'] === 1 ? 'ระงับการใช้งาน' : 'เปิดใช้งาน' ?>บัญชี <?= e($r['full_name']) ?>?" <?= (int) $r['status'] === 1 ? 'data-danger' : '' ?>><?= csrf_field() ?>
                        <input type="hidden" name="action" value="toggle"><input type="hidden" name="id" value="<?= (int) $r['id'] ?>"><input type="hidden" name="q" value="<?= e($q) ?>">
                        <button class="btn btn-sm <?= (int) $r['status'] === 1 ? 'btn-danger' : 'btn-ok' ?>" type="submit" title="<?= (int) $r['status'] === 1 ? 'ระงับ' : 'เปิดใช้งาน' ?>"><?= icon((int) $r['status'] === 1 ? 'lock' : 'check') ?></button></form>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        <?php if (!$rows): ?><tr><td colspan="7" class="empty">ไม่พบผู้ใช้</td></tr><?php endif; ?>
        </tbody>
    </table></div>
    <?= pager_html($page, $pages, $total) ?>
</div>

<dialog class="modal wide" id="dlg-user">
    <form method="post" autocomplete="off">
        <div class="modal-head"><h3>ผู้ใช้</h3><button class="modal-x" type="button" data-close>×</button></div>
        <div class="modal-body">
            <?= csrf_field() ?><input type="hidden" name="action" value="save"><input type="hidden" name="id"><input type="hidden" name="q" value="<?= e($q) ?>">
            <div class="form-grid">
                <div class="full form-grid" data-new-only>
                    <label>ชื่อผู้ใช้ (ภาษาอังกฤษ) <span class="req">*</span><input name="username" maxlength="50" pattern="[A-Za-z0-9._\-]{3,50}" autocomplete="off"></label>
                    <label>รหัสผ่าน (อย่างน้อย 8 ตัว) <span class="req">*</span><input type="password" name="password" minlength="8" autocomplete="new-password"></label>
                </div>
                <label class="full">ชื่อ-สกุล <span class="req">*</span><input name="full_name" required maxlength="150"></label>
                <label>อีเมล<input type="email" name="email" maxlength="100"></label>
                <label>โทรศัพท์<input name="phone" maxlength="20"></label>
                <label>ห้องปฏิบัติงาน / แผนก<input name="department" list="dl-dept" maxlength="100"></label>
                <label>สิทธิ์การใช้งาน<select name="role"><?= options(role_labels()) ?></select></label>
                <label>ตำแหน่ง<input name="position" list="dl-pos" maxlength="100"></label>
                <label>ระดับตำแหน่ง<input name="position_level" list="dl-level" maxlength="100"></label>
            </div>
            <datalist id="dl-dept"><?php foreach ($depts as $d): ?><option value="<?= e($d) ?>"><?php endforeach; ?></datalist>
            <datalist id="dl-pos"><?php foreach ($positions as $d): ?><option value="<?= e($d) ?>"><?php endforeach; ?></datalist>
            <datalist id="dl-level"><?php foreach ($levels as $d): ?><option value="<?= e($d) ?>"><?php endforeach; ?></datalist>
        </div>
        <div class="modal-foot"><button class="btn" type="button" data-close>ยกเลิก</button><button class="btn btn-primary" type="submit"><?= icon('check') ?> บันทึก</button></div>
    </form>
</dialog>
<?php page_footer();
