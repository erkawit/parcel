<?php
require __DIR__ . '/inc/bootstrap.php';
require __DIR__ . '/inc/upload.php';
require_role('admin');
$pdo = db();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $a = post('action');

    if ($a === 'general') {
        $logo = null;
        if (upload_present('logo')) {
            try {
                $logo = save_image_upload($_FILES['logo'], 'logo', 2097152, 512);
            } catch (UploadError $e) {
                flash('error', 'โลโก้: ' . $e->getMessage());
                redirect('settings.php');
            }
        }
        $sql = 'UPDATE system_settings SET org_name = ?, org_name_en = ?, agency_name = ?' . ($logo ? ', logo_path = ?' : '') . ' WHERE id = 1';
        $vals = [mb_substr(post('org_name'), 0, 255) ?: APP_NAME_DEFAULT, mb_substr(post('org_name_en'), 0, 255), mb_substr(post('agency_name'), 0, 255)];
        if ($logo) $vals[] = $logo;
        $old = settings('logo_path');
        $pdo->prepare($sql)->execute($vals);
        if ($logo && $old && strpos($old, 'uploads/logo/') === 0) delete_upload($old);
        log_activity(uid(), 'settings_update', 'แก้ไขข้อมูลหน่วยงาน');
        flash('success', 'บันทึกการตั้งค่าแล้ว');
        redirect('settings.php');
    }

    if ($a === 'documents') {
        $fields = ['doc_unit' => 255, 'finance_unit' => 255, 'approver_title' => 255, 'chief_title' => 255, 'agency_address' => 500,
            'agency_phone' => 100, 'doc_prefix' => 50, 'delegation_text' => 2000, 'budget_default' => 255];
        $sets = [];
        $vals = [];
        foreach ($fields as $f => $len) {
            $sets[] = "$f = ?";
            $v = mb_substr(post($f), 0, $len);
            $vals[] = $v === '' ? null : $v;
        }
        $font = in_array(post('doc_font'), ['TH SarabunIT๙', 'TH SarabunPSK', 'TH Sarabun New'], true) ? post('doc_font') : 'TH SarabunIT๙';
        $sets[] = 'doc_font = ?';
        $vals[] = $font;
        $pdo->prepare('UPDATE system_settings SET ' . implode(', ', $sets) . ' WHERE id = 1')->execute($vals);
        log_activity(uid(), 'settings_documents', 'แก้ไขค่าตั้งเอกสารราชการ');
        flash('success', 'บันทึกค่าตั้งเอกสารราชการแล้ว');
        redirect('settings.php');
    }

    if ($a === 'telegram') {
        $token = trim(post('telegram_bot_token'));
        if ($token === '********') $token = (string) settings('telegram_bot_token');
        if ($token !== '' && !preg_match('/^\d+:[A-Za-z0-9_-]{20,}$/', $token)) {
            flash('error', 'รูปแบบ Bot Token ไม่ถูกต้อง');
            redirect('settings.php');
        }
        $username = '';
        if ($token !== '') {
            $me = telegram_api($token, 'getMe');
            if (empty($me['ok'])) {
                flash('error', 'ตรวจสอบ Bot Token ไม่ผ่าน: ' . ($me['error'] ?? ''));
                redirect('settings.php');
            }
            $username = $me['data']['username'] ?? '';
        }
        $pdo->prepare('UPDATE system_settings SET telegram_enabled = ?, telegram_bot_token = ?, telegram_bot_username = ?, telegram_admin_chat_ids = ? WHERE id = 1')
            ->execute([post('telegram_enabled') === '1' ? 1 : 0, $token ?: null, $username ?: null, mb_substr(post('telegram_admin_chat_ids'), 0, 1000) ?: null]);
        log_activity(uid(), 'settings_telegram', 'แก้ไขการตั้งค่า Telegram');
        flash('success', 'บันทึกการตั้งค่า Telegram แล้ว' . ($username ? " (บอท @$username)" : ''));
        redirect('settings.php');
    }

    if ($a === 'telegram_test') {
        $sent = telegram_notify_admins("<b>✅ ทดสอบการแจ้งเตือน</b>\nจาก " . tg(app_name()));
        flash($sent ? 'success' : 'error', $sent ? "ส่งข้อความทดสอบสำเร็จ $sent ห้อง" : 'ส่งไม่สำเร็จ — ตรวจสอบว่าเปิดใช้งาน ใส่ Chat ID ผู้ดูแล และได้กด Start กับบอทแล้ว');
        redirect('settings.php');
    }
}

$s = settings();
$chatIds = [];
if (get('discover') && !empty($s['telegram_bot_token'])) {
    $r = telegram_api($s['telegram_bot_token'], 'getUpdates');
    foreach (($r['data'] ?? []) as $u) {
        $chat = $u['message']['chat'] ?? ($u['my_chat_member']['chat'] ?? null);
        if ($chat) $chatIds[$chat['id']] = trim(($chat['title'] ?? '') . ' ' . ($chat['first_name'] ?? '') . ' ' . ($chat['last_name'] ?? '') . (isset($chat['username']) ? ' @' . $chat['username'] : ''));
    }
}

page_header('ตั้งค่าระบบ', 'settings');
?>
<div class="grid-2">
    <form class="card" method="post" enctype="multipart/form-data">
        <?= card_head('ข้อมูลหน่วยงาน') ?>
        <?= csrf_field() ?><input type="hidden" name="action" value="general">
        <div class="form-grid">
            <label class="full">ชื่อระบบ (ภาษาไทย)<input name="org_name" value="<?= e($s['org_name'] ?? '') ?>" maxlength="255"></label>
            <label class="full">ชื่อระบบ (ภาษาอังกฤษ)<input name="org_name_en" value="<?= e($s['org_name_en'] ?? '') ?>" maxlength="255"></label>
            <label class="full">ชื่อหน่วยงาน (ใช้ในเอกสาร)<input name="agency_name" value="<?= e($s['agency_name'] ?? '') ?>" maxlength="255"></label>
            <div class="full">
                <label>โลโก้</label>
                <div class="btn-row" style="margin-top:6px">
                    <img id="logo-preview" src="<?= e(logo_url()) ?>" alt="" style="width:72px;height:72px;object-fit:contain;border:1px solid var(--line);border-radius:10px;padding:4px;background:#fff">
                    <div style="flex:1"><input type="file" name="logo" accept="image/png,image/jpeg,image/webp" data-preview="logo-preview"><span class="hint">PNG พื้นใส ขนาดไม่เกิน 2 MB</span></div>
                </div>
            </div>
        </div>
        <div class="form-actions"><button class="btn btn-primary" type="submit"><?= icon('check') ?> บันทึก</button></div>
    </form>

    <div class="card">
        <?= card_head('แจ้งเตือนผ่าน Telegram') ?>
        <form method="post">
            <?= csrf_field() ?><input type="hidden" name="action" value="telegram">
            <div class="form-grid">
                <label class="full check"><input type="checkbox" name="telegram_enabled" value="1" <?= !empty($s['telegram_enabled']) ? 'checked' : '' ?>> เปิดใช้งานการแจ้งเตือน</label>
                <label class="full">Bot Token <?= !empty($s['telegram_bot_username']) ? '<span class="hint" style="display:inline">(บอท @' . e($s['telegram_bot_username']) . ')</span>' : '' ?>
                    <input name="telegram_bot_token" value="<?= !empty($s['telegram_bot_token']) ? '********' : '' ?>" autocomplete="off" placeholder="123456:ABC...">
                    <span class="hint">ได้จาก @BotFather — ระบบจะไม่แสดง Token เดิม (ปล่อย ******** ไว้ถ้าไม่เปลี่ยน)</span></label>
                <label class="full">Chat ID ของผู้ดูแล (คั่นด้วยจุลภาค)<input name="telegram_admin_chat_ids" value="<?= e($s['telegram_admin_chat_ids'] ?? '') ?>" maxlength="1000">
                    <span class="hint">รับแจ้งเตือนเมื่อมีคำขอซ่อม/ขอซื้อใหม่</span></label>
            </div>
            <div class="form-actions">
                <button class="btn btn-primary" type="submit"><?= icon('check') ?> บันทึก</button>
                <?php if (!empty($s['telegram_bot_token'])): ?><a class="btn" href="?discover=1"><?= icon('search') ?> ค้นหา Chat ID</a><?php endif; ?>
            </div>
        </form>
        <?php if (!empty($s['telegram_enabled'])): ?>
        <form method="post" style="margin-top:10px"><?= csrf_field() ?><input type="hidden" name="action" value="telegram_test">
            <button class="btn btn-sm" type="submit"><?= icon('send') ?> ส่งข้อความทดสอบถึงผู้ดูแล</button></form>
        <?php endif; ?>
        <?php if (get('discover')): ?>
            <div class="note" style="margin-top:12px">
                <?php if ($chatIds): ?>
                    <b>Chat ID ที่พบ (จากข้อความล่าสุดที่ส่งหาบอท)</b><br>
                    <?php foreach ($chatIds as $cid => $name): ?><code><?= e($cid) ?></code> — <?= e($name) ?><br><?php endforeach; ?>
                <?php else: ?>
                    ไม่พบ — ให้ผู้ใช้เปิดแชทกับบอทแล้วพิมพ์ /start ก่อน จากนั้นกดค้นหาอีกครั้ง
                <?php endif; ?>
            </div>
        <?php endif; ?>
    </div>
</div>

<form class="card" method="post" style="margin-top:16px">
    <?= card_head('ค่าตั้งเอกสารราชการ (ใช้ในเอกสาร Word จัดซื้อจัดจ้าง)') ?>
    <?= csrf_field() ?><input type="hidden" name="action" value="documents">
    <div class="form-grid">
        <label>ส่วนราชการ (บรรทัด "ส่วนราชการ" ในบันทึกข้อความ)<input name="doc_unit" value="<?= e($s['doc_unit'] ?? '') ?>" maxlength="255" placeholder="เช่น สำนักอำนวยการประจำศาลจังหวัดอุดรธานี"></label>
        <label>หน่วยงานผู้ดำเนินการจัดซื้อ<input name="finance_unit" value="<?= e($s['finance_unit'] ?? '') ?>" maxlength="255" placeholder="เช่น ส่วนคลัง"></label>
        <label>ตำแหน่งผู้มีอำนาจอนุมัติ (คำขึ้นต้น "เรียน")<input name="approver_title" value="<?= e($s['approver_title'] ?? '') ?>" maxlength="255" placeholder="เช่น ผู้อำนวยการสำนักอำนวยการประจำศาลจังหวัดอุดรธานี"></label>
        <label>ตำแหน่งหัวหน้าส่วนราชการ (ผู้ให้ความเห็นชอบ)<input name="chief_title" value="<?= e($s['chief_title'] ?? '') ?>" maxlength="255" placeholder="เช่น ผู้พิพากษาหัวหน้าศาลจังหวัดอุดรธานี (ว่าง = ไม่มีขั้นนี้)"></label>
        <label>ที่ (เลขหนังสือภายนอก)<input name="doc_prefix" value="<?= e($s['doc_prefix'] ?? '') ?>" maxlength="50" placeholder="เช่น ศย ๑๑๒.๑"></label>
        <label>โทรศัพท์หน่วยงาน<input name="agency_phone" value="<?= e($s['agency_phone'] ?? '') ?>" maxlength="100"></label>
        <label class="full">ที่อยู่หน่วยงาน (หัวหนังสือภายนอก / ใบสั่งซื้อ — ขึ้นบรรทัดใหม่ได้)<textarea name="agency_address" rows="2" maxlength="500"><?= e($s['agency_address'] ?? '') ?></textarea></label>
        <label class="full">ข้อความอำนาจอนุมัติ (ต่อท้ายข้อ "อนุมัติให้ดำเนินการ...")<textarea name="delegation_text" rows="2" maxlength="2000" placeholder="เช่น ซึ่งวงเงินดังกล่าว ผู้อำนวยการ... มีอำนาจอนุมัติได้ตามคำสั่งมอบอำนาจ ที่ .../... ลงวันที่ ..."><?= e($s['delegation_text'] ?? '') ?></textarea></label>
        <label>แหล่งเงินเริ่มต้น<input name="budget_default" value="<?= e($s['budget_default'] ?? '') ?>" maxlength="255" placeholder="เช่น เงินงบประมาณประจำปีงบประมาณ พ.ศ. 2569"></label>
        <label>ฟอนต์เอกสาร<select name="doc_font"><?= options(['TH SarabunIT๙' => 'TH SarabunIT๙ (ตัวเลขไทย)', 'TH SarabunPSK' => 'TH SarabunPSK (ตัวเลขอารบิก)', 'TH Sarabun New' => 'TH Sarabun New'], $s['doc_font'] ?? 'TH SarabunIT๙') ?></select></label>
    </div>
    <div class="form-actions"><button class="btn btn-primary" type="submit"><?= icon('check') ?> บันทึก</button></div>
</form>

<div class="card">
    <?= card_head('ข้อมูลระบบ') ?>
    <dl class="dl">
        <dt>เวอร์ชัน</dt><dd><?= e(APP_VERSION) ?></dd>
        <dt>PHP</dt><dd><?= e(PHP_VERSION) ?></dd>
        <dt>ฐานข้อมูล</dt><dd><?= is_pg() ? 'Neon / PostgreSQL' : 'MySQL / MariaDB' ?></dd>
        <dt>สร้างเอกสาร Word</dt><dd><?= is_file(APP_ROOT . '/vendor/autoload.php') ? badge('พร้อมใช้งาน', 'b-ok') : badge('ยังไม่ติดตั้ง (คัดลอกโฟลเดอร์ vendor)', 'b-bad') ?></dd>
        <dt>ย่อรูปภาพ (GD)</dt><dd><?= function_exists('imagecreatefromstring') ? badge('พร้อมใช้งาน', 'b-ok') : badge('ไม่มี — รูปจะถูกเก็บตามต้นฉบับ', 'b-warn') ?></dd>
        <?php if (is_pg()): ?><dt>นำเข้าข้อมูล</dt><dd><a class="btn btn-sm" href="<?= e(url('import_sql.php')) ?>"><?= icon('upload') ?> นำเข้าจากไฟล์ SQL (MySQL)</a></dd><?php endif; ?>
        <dt>หมดเวลาใช้งาน</dt><dd><?= (int) $GLOBALS['config']['session_idle_minutes'] ?> นาที (แก้ได้ที่ config.php)</dd>
    </dl>
</div>
<?php page_footer();
