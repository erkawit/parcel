<?php
require __DIR__ . '/inc/bootstrap.php';
require_login();
$pdo = db();
$u = current_user();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $a = post('action');

    if ($a === 'profile') {
        $name = mb_substr(post('full_name'), 0, 150);
        $email = mb_substr(post('email'), 0, 100);
        if ($name === '') { flash('error', 'กรุณากรอกชื่อ-สกุล'); redirect('profile.php'); }
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) { flash('error', 'รูปแบบอีเมลไม่ถูกต้อง'); redirect('profile.php'); }
        $pdo->prepare('UPDATE users SET full_name = ?, email = ?, phone = ? WHERE id = ?')->execute([$name, $email ?: null, mb_substr(post('phone'), 0, 20) ?: null, uid()]);
        log_activity(uid(), 'profile_update', 'แก้ไขข้อมูลส่วนตัว');
        flash('success', 'บันทึกข้อมูลส่วนตัวแล้ว');
        redirect('profile.php');
    }

    if ($a === 'password') {
        $cur = (string) ($_POST['current_password'] ?? '');
        $new = (string) ($_POST['new_password'] ?? '');
        $confirm = (string) ($_POST['confirm_password'] ?? '');
        $err = null;
        if (!password_verify($cur, $u['password'])) $err = 'รหัสผ่านปัจจุบันไม่ถูกต้อง';
        elseif (strlen($new) < 8) $err = 'รหัสผ่านใหม่ต้องมีอย่างน้อย 8 ตัวอักษร';
        elseif (!preg_match('/[A-Za-z]/', $new) || !preg_match('/\d/', $new)) $err = 'รหัสผ่านใหม่ต้องมีทั้งตัวอักษรและตัวเลข';
        elseif ($new !== $confirm) $err = 'ยืนยันรหัสผ่านใหม่ไม่ตรงกัน';
        elseif ($new === $cur) $err = 'รหัสผ่านใหม่ต้องไม่ซ้ำกับรหัสผ่านเดิม';
        if ($err) {
            flash('error', $err);
            redirect('profile.php#password');
        }
        $pdo->prepare('UPDATE users SET password = ? WHERE id = ?')->execute([password_hash($new, PASSWORD_DEFAULT), uid()]);
        session_regenerate_id(true);
        log_activity(uid(), 'password_change', 'เปลี่ยนรหัสผ่าน');
        flash('success', 'เปลี่ยนรหัสผ่านเรียบร้อย');
        redirect('profile.php');
    }

    if ($a === 'telegram') {
        $chat = preg_replace('/[^0-9\-]/', '', post('telegram_chat_id'));
        $pdo->prepare('UPDATE users SET telegram_chat_id = ?, telegram_notify_service = ?, telegram_notify_transfer = ?, telegram_notify_committee = ? WHERE id = ?')
            ->execute([$chat ?: null, post('n_service') ? 1 : 0, post('n_transfer') ? 1 : 0, post('n_committee') ? 1 : 0, uid()]);
        flash('success', 'บันทึกการแจ้งเตือนแล้ว');
        redirect('profile.php');
    }

    if ($a === 'telegram_test') {
        $r = telegram_send($u['telegram_chat_id'], "<b>✅ ทดสอบการแจ้งเตือน</b>\nสวัสดีคุณ " . tg($u['full_name']));
        flash(!empty($r['ok']) ? 'success' : 'error', !empty($r['ok']) ? 'ส่งข้อความทดสอบแล้ว ตรวจสอบที่ Telegram ของคุณ' : 'ส่งไม่สำเร็จ: ' . ($r['error'] ?? ''));
        redirect('profile.php');
    }
}

$committees = $pdo->prepare('SELECT o.*, cm.role FROM committee_members cm JOIN committee_orders o ON o.id = cm.order_id WHERE cm.user_id = ? ORDER BY o.fiscal_year DESC');
$committees->execute([uid()]);
$committees = $committees->fetchAll();
$tgCfg = telegram_settings();

page_header('ข้อมูลส่วนตัว', '');
?>
<div class="grid-2">
    <form class="card" method="post">
        <?= card_head('ข้อมูลส่วนตัว') ?>
        <?= csrf_field() ?><input type="hidden" name="action" value="profile">
        <dl class="dl" style="margin-bottom:14px">
            <dt>ชื่อผู้ใช้</dt><dd><?= e($u['username']) ?></dd>
            <dt>สิทธิ์</dt><dd><?= e(role_label($u['role'])) ?></dd>
            <dt>ห้อง/แผนก</dt><dd><?= e($u['department'] ?: '-') ?></dd>
            <dt>ตำแหน่ง</dt><dd><?= e(trim($u['position'] . ' ' . $u['position_level']) ?: '-') ?></dd>
        </dl>
        <div class="form-grid">
            <label class="full">ชื่อ-สกุล <span class="req">*</span><input name="full_name" value="<?= e($u['full_name']) ?>" required maxlength="150"></label>
            <label>อีเมล<input type="email" name="email" value="<?= e($u['email']) ?>" maxlength="100"></label>
            <label>โทรศัพท์<input name="phone" value="<?= e($u['phone']) ?>" maxlength="20"></label>
        </div>
        <p class="hint">ห้อง/แผนก ตำแหน่ง และสิทธิ์ แก้ไขได้โดยผู้ดูแลระบบ</p>
        <div class="form-actions"><button class="btn btn-primary" type="submit"><?= icon('check') ?> บันทึก</button></div>
    </form>

    <form class="card" method="post" id="password" autocomplete="off">
        <?= card_head('เปลี่ยนรหัสผ่าน') ?>
        <?= csrf_field() ?><input type="hidden" name="action" value="password">
        <div class="form-grid">
            <label class="full pw-wrap">รหัสผ่านปัจจุบัน<input type="password" name="current_password" required autocomplete="current-password"><button type="button" class="pw-toggle" aria-label="แสดงรหัสผ่าน"><?= icon('eye') ?></button></label>
            <label class="full pw-wrap">รหัสผ่านใหม่<input type="password" name="new_password" required minlength="8" autocomplete="new-password"><button type="button" class="pw-toggle" aria-label="แสดงรหัสผ่าน"><?= icon('eye') ?></button></label>
            <label class="full pw-wrap">ยืนยันรหัสผ่านใหม่<input type="password" name="confirm_password" required minlength="8" autocomplete="new-password"><button type="button" class="pw-toggle" aria-label="แสดงรหัสผ่าน"><?= icon('eye') ?></button></label>
        </div>
        <p class="hint">อย่างน้อย 8 ตัวอักษร มีทั้งตัวอักษรและตัวเลข</p>
        <div class="form-actions"><button class="btn btn-primary" type="submit"><?= icon('key') ?> เปลี่ยนรหัสผ่าน</button></div>
    </form>
</div>

<div class="grid-2" style="margin-top:16px">
    <div class="card">
        <?= card_head('แจ้งเตือนผ่าน Telegram') ?>
        <?php if (!$tgCfg['enabled']): ?>
            <div class="empty">ผู้ดูแลระบบยังไม่ได้เปิดใช้งาน Telegram</div>
        <?php else: ?>
        <form method="post">
            <?= csrf_field() ?><input type="hidden" name="action" value="telegram">
            <ol class="small" style="margin-top:0;padding-left:18px">
                <li>เปิด Telegram ค้นหาบอท <b>@<?= e($tgCfg['username'] ?: '-') ?></b> แล้วกด Start</li>
                <li>ค้นหาบอท <b>@userinfobot</b> เพื่อดู Chat ID ของคุณ (ตัวเลข)</li>
                <li>นำ Chat ID มากรอกด้านล่าง แล้วกดบันทึก</li>
            </ol>
            <label>Chat ID<input name="telegram_chat_id" value="<?= e($u['telegram_chat_id']) ?>" maxlength="64" inputmode="numeric"></label>
            <div style="margin-top:10px">
                <label class="check"><input type="checkbox" name="n_service" value="1" <?= (int) $u['telegram_notify_service'] ? 'checked' : '' ?>> สถานะแจ้งซ่อม / ขอซื้อ</label>
                <label class="check"><input type="checkbox" name="n_transfer" value="1" <?= (int) $u['telegram_notify_transfer'] ? 'checked' : '' ?>> การโอนย้ายครุภัณฑ์</label>
                <label class="check"><input type="checkbox" name="n_committee" value="1" <?= (int) $u['telegram_notify_committee'] ? 'checked' : '' ?>> คณะกรรมการ / การตรวจสอบประจำปี</label>
            </div>
            <div class="form-actions"><button class="btn btn-primary" type="submit"><?= icon('check') ?> บันทึก</button></div>
        </form>
        <?php if ($u['telegram_chat_id']): ?>
        <form method="post" style="margin-top:8px"><?= csrf_field() ?><input type="hidden" name="action" value="telegram_test"><button class="btn btn-sm" type="submit"><?= icon('send') ?> ส่งข้อความทดสอบ</button></form>
        <?php endif; ?>
        <?php endif; ?>
    </div>

    <div class="card">
        <?= card_head('ประวัติการเป็นคณะกรรมการ') ?>
        <?php if (!$committees): ?><div class="empty">ยังไม่มีประวัติ</div><?php else: ?>
        <div class="table-wrap"><table><tbody>
            <?php foreach ($committees as $c): ?>
                <tr><td>ปีงบ <?= e($c['fiscal_year']) ?><span class="sub"><?= $c['order_number'] ? 'คำสั่งที่ ' . e($c['order_number']) : '' ?></span></td>
                    <td><?= e(committee_roles()[$c['role']] ?? $c['role']) ?></td>
                    <td class="actions"><?php if ($c['pdf_file']): ?><a class="btn btn-sm" href="<?= e(file_url($c['pdf_file'])) ?>" target="_blank" rel="noopener"><?= icon('file') ?> คำสั่ง</a><?php endif; ?></td></tr>
            <?php endforeach; ?>
        </tbody></table></div>
        <?php endif; ?>
    </div>
</div>
<?php page_footer();
