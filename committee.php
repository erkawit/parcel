<?php
require __DIR__ . '/inc/bootstrap.php';
require __DIR__ . '/inc/upload.php';
require_role('admin', 'supply_officer');
$pdo = db();

function committee_load($id)
{
    $st = db()->prepare('SELECT * FROM committee_orders WHERE id = ?');
    $st->execute([(int) $id]);
    $o = $st->fetch();
    if ($o) {
        $m = db()->prepare("SELECT cm.user_id, cm.role, u.full_name, u.position FROM committee_members cm JOIN users u ON u.id = cm.user_id
            WHERE cm.order_id = ? ORDER BY CASE cm.role WHEN 'chairman' THEN 1 WHEN 'member' THEN 2 ELSE 3 END, u.full_name");
        $m->execute([(int) $id]);
        $o['members'] = $m->fetchAll();
    }
    return $o;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = post('action');

    if ($action === 'save') {
        $id = int_or_null(post('id'));
        $year = (int) post('fiscal_year');
        $orderNo = mb_substr(post('order_number'), 0, 100);
        $orderDate = date_or_null(post('order_date'));
        $desc = mb_substr(post('description'), 0, 3000);
        $members = [];
        foreach ((array) ($_POST['member_user'] ?? []) as $i => $uidm) {
            $uidm = (int) $uidm;
            $role = $_POST['member_role'][$i] ?? 'member';
            if ($uidm && isset(committee_roles()[$role])) $members[$uidm] = $role;
        }
        $back = $id ? ['edit' => $id] : ['new' => 1];
        if ($year < 2500 || $year > 2700) { flash('error', 'กรุณาระบุปีงบประมาณ (พ.ศ.)'); redirect('committee.php', $back); }
        if (!$members) { flash('error', 'กรุณาเพิ่มกรรมการอย่างน้อย 1 คน'); redirect('committee.php', $back); }

        $pdf = null;
        if (upload_present('pdf_file')) {
            try {
                $pdf = save_pdf_upload($_FILES['pdf_file'], 'committee_orders');
            } catch (UploadError $e) {
                flash('error', 'ไฟล์คำสั่ง: ' . $e->getMessage());
                redirect('committee.php', $back);
            }
        }

        $pdo->beginTransaction();
        $isNew = !$id;
        $oldPdf = null;
        if ($id) {
            $old = committee_load($id);
            $oldPdf = $old['pdf_file'] ?? null;
            $sql = 'UPDATE committee_orders SET fiscal_year = ?, order_number = ?, order_date = ?, description = ?' . ($pdf ? ', pdf_file = ?' : '') . ' WHERE id = ?';
            $vals = [$year, $orderNo ?: null, $orderDate, $desc ?: null];
            if ($pdf) $vals[] = $pdf;
            $vals[] = $id;
            $pdo->prepare($sql)->execute($vals);
            $pdo->prepare('DELETE FROM committee_members WHERE order_id = ?')->execute([$id]);
        } else {
            $pdo->prepare('INSERT INTO committee_orders (fiscal_year, order_number, order_date, description, pdf_file, created_by) VALUES (?, ?, ?, ?, ?, ?)')
                ->execute([$year, $orderNo ?: null, $orderDate, $desc ?: null, $pdf, uid()]);
            $id = (int) $pdo->lastInsertId();
        }
        $ins = $pdo->prepare('INSERT INTO committee_members (order_id, user_id, role) VALUES (?, ?, ?)');
        foreach ($members as $m => $role) $ins->execute([$id, $m, $role]);
        $pdo->commit();
        if ($pdf && $oldPdf) delete_upload($oldPdf);

        if ($isNew) {
            foreach ($members as $m => $role) {
                $label = committee_roles()[$role];
                notify($m, 'แต่งตั้งคณะกรรมการตรวจสอบครุภัณฑ์', "คุณได้รับแต่งตั้งเป็น{$label} ปีงบประมาณ $year", 'profile.php');
                telegram_notify_user($m, 'committee', "<b>📋 แต่งตั้งคณะกรรมการตรวจสอบครุภัณฑ์</b>\nปีงบประมาณ: <b>$year</b>" . ($orderNo ? "\nเลขที่คำสั่ง: " . tg($orderNo) : '') . "\nท่านได้รับแต่งตั้งเป็น: <b>" . tg($label) . "</b>");
            }
        }
        log_activity(uid(), 'committee_save', ($isNew ? 'สร้าง' : 'แก้ไข') . "คำสั่งแต่งตั้งกรรมการ ปีงบ $year");
        flash('success', 'บันทึกคำสั่งแต่งตั้งเรียบร้อย');
        redirect('committee.php');
    }

    if ($action === 'upload_report') {
        $id = (int) post('id');
        if (!committee_load($id) || !upload_present('report_file')) {
            flash('error', 'กรุณาเลือกไฟล์รายงาน');
            redirect('committee.php');
        }
        try {
            $path = save_pdf_upload($_FILES['report_file'], 'committee_reports');
        } catch (UploadError $e) {
            flash('error', $e->getMessage());
            redirect('committee.php');
        }
        $old = committee_load($id)['meeting_report_file'];
        $pdo->prepare('UPDATE committee_orders SET meeting_report_file = ?, meeting_report_uploaded_at = NOW(), meeting_report_uploaded_by = ? WHERE id = ?')->execute([$path, uid(), $id]);
        if ($old) delete_upload($old);
        log_activity(uid(), 'committee_report', "อัปโหลดรายงานการประชุม คำสั่ง ID $id");
        flash('success', 'อัปโหลดรายงานการประชุมแล้ว');
        redirect('committee.php');
    }

    if ($action === 'toggle') {
        $id = (int) post('id');
        $pdo->prepare("UPDATE committee_orders SET status = CASE WHEN status = 'active' THEN 'inactive' ELSE 'active' END WHERE id = ?")->execute([$id]);
        flash('success', 'เปลี่ยนสถานะคำสั่งแล้ว');
        redirect('committee.php');
    }
}

$users = $pdo->query("SELECT id, CONCAT(full_name, CASE WHEN position IS NULL OR position = '' THEN '' ELSE CONCAT(' — ', position) END) FROM users WHERE status = 1 ORDER BY full_name")->fetchAll(PDO::FETCH_KEY_PAIR);
$editing = null;
if (get('edit')) $editing = committee_load(get('edit'));
$showForm = get('new') || $editing;

$orders = $pdo->query("SELECT o.*, (SELECT COUNT(*) FROM committee_members m WHERE m.order_id = o.id) AS member_count,
        (SELECT " . sql_group_concat('u.full_name', "CASE m.role WHEN 'chairman' THEN 1 WHEN 'member' THEN 2 ELSE 3 END") . " FROM committee_members m JOIN users u ON u.id = m.user_id WHERE m.order_id = o.id) AS member_names
    FROM committee_orders o ORDER BY o.fiscal_year DESC, o.id DESC")->fetchAll();

page_header('คณะกรรมการตรวจสอบครุภัณฑ์', 'committee');
?>
<?php if ($showForm):
    $f = $editing ?: ['id' => null, 'fiscal_year' => current_fiscal_year(), 'order_number' => '', 'order_date' => '', 'description' => '', 'pdf_file' => null, 'members' => []];
    if (!$f['members']) $f['members'] = [['user_id' => null, 'role' => 'chairman'], ['user_id' => null, 'role' => 'member'], ['user_id' => null, 'role' => 'secretary']]; ?>
<form class="card" method="post" enctype="multipart/form-data">
    <?= card_head($editing ? 'แก้ไขคำสั่งแต่งตั้ง' : 'สร้างคำสั่งแต่งตั้งใหม่') ?>
    <?= csrf_field() ?><input type="hidden" name="action" value="save">
    <?php if ($f['id']): ?><input type="hidden" name="id" value="<?= (int) $f['id'] ?>"><?php endif; ?>
    <div class="form-grid cols-3">
        <label>ปีงบประมาณ (พ.ศ.) <span class="req">*</span><input type="number" name="fiscal_year" value="<?= e($f['fiscal_year']) ?>" min="2500" max="2700" required></label>
        <label>เลขที่คำสั่ง<input name="order_number" value="<?= e($f['order_number']) ?>" maxlength="100"></label>
        <label>วันที่คำสั่ง<input type="date" name="order_date" value="<?= e($f['order_date']) ?>"></label>
        <label class="full">รายละเอียด<input name="description" value="<?= e($f['description']) ?>" maxlength="3000"></label>
        <label class="full">ไฟล์คำสั่ง (PDF ไม่เกิน 10 MB)<?= $f['pdf_file'] ? ' — <a href="' . e(file_url($f['pdf_file'])) . '" target="_blank" rel="noopener">ไฟล์ปัจจุบัน</a> (เลือกไฟล์ใหม่เพื่อแทนที่)' : '' ?>
            <input type="file" name="pdf_file" accept="application/pdf"></label>
    </div>
    <h3 style="margin:18px 0 8px;font-size:16px">รายชื่อกรรมการ</h3>
    <div class="table-wrap"><table>
        <thead><tr><th>ชื่อ-สกุล</th><th style="width:240px">ตำแหน่งในคณะกรรมการ</th><th style="width:50px"></th></tr></thead>
        <tbody id="members">
        <?php foreach ($f['members'] as $m): ?>
            <tr><td><select name="member_user[]"><?= options($users, $m['user_id'], '— เลือกผู้ใช้ —') ?></select></td>
                <td><select name="member_role[]"><?= options(committee_roles(), $m['role']) ?></select></td>
                <td><button class="btn btn-sm btn-danger" type="button" data-remove-row>×</button></td></tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <template id="tpl-member"><tr><td><select name="member_user[]"><?= options($users, null, '— เลือกผู้ใช้ —') ?></select></td>
        <td><select name="member_role[]"><?= options(committee_roles(), 'member') ?></select></td>
        <td><button class="btn btn-sm btn-danger" type="button" data-remove-row>×</button></td></tr></template>
    <button class="btn btn-sm" type="button" style="margin-top:8px" data-add-row="tpl-member" data-target="members"><?= icon('plus') ?> เพิ่มกรรมการ</button>
    <div class="form-actions">
        <button class="btn btn-primary" type="submit"><?= icon('check') ?> บันทึก</button>
        <a class="btn" href="<?= e(url('committee.php')) ?>">ยกเลิก</a>
    </div>
</form>
<?php else: ?>
<div class="page-actions"><a class="btn btn-primary" href="<?= e(url('committee.php', ['new' => 1])) ?>"><?= icon('plus') ?> สร้างคำสั่งแต่งตั้ง</a></div>
<?php endif; ?>

<div class="card" <?= $showForm ? 'style="margin-top:16px"' : '' ?>>
    <?= card_head('คำสั่งแต่งตั้งทั้งหมด') ?>
    <div class="table-wrap"><table>
        <thead><tr><th>ปีงบ</th><th>เลขที่คำสั่ง</th><th>วันที่</th><th>กรรมการ</th><th>เอกสาร</th><th>สถานะ</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($orders as $o): ?>
            <tr>
                <td class="code"><?= e($o['fiscal_year']) ?></td>
                <td><?= e($o['order_number'] ?: '-') ?></td>
                <td><?= e(thai_date($o['order_date'])) ?></td>
                <td><?= (int) $o['member_count'] ?> คน<span class="sub"><?= e(mb_strimwidth((string) $o['member_names'], 0, 90, '…')) ?></span></td>
                <td>
                    <?php if ($o['pdf_file']): ?><a class="btn btn-sm" href="<?= e(file_url($o['pdf_file'])) ?>" target="_blank" rel="noopener"><?= icon('file') ?> คำสั่ง</a><?php endif; ?>
                    <?php if ($o['meeting_report_file']): ?><a class="btn btn-sm" href="<?= e(file_url($o['meeting_report_file'])) ?>" target="_blank" rel="noopener"><?= icon('file') ?> รายงานประชุม</a><?php endif; ?>
                </td>
                <td><?= $o['status'] === 'active' ? badge('ใช้งาน', 'b-ok') : badge('ไม่ใช้งาน', 'b-muted') ?></td>
                <td class="actions">
                    <a class="btn btn-sm" href="<?= e(url('committee.php', ['edit' => $o['id']])) ?>" title="แก้ไข"><?= icon('edit') ?></a>
                    <button class="btn btn-sm" type="button" data-open="dlg-report" data-fill='<?= e(json_encode(['id' => (int) $o['id']])) ?>' title="อัปโหลดรายงานการประชุม"><?= icon('upload') ?></button>
                    <form method="post" data-confirm="เปลี่ยนสถานะคำสั่งนี้?"><?= csrf_field() ?><input type="hidden" name="action" value="toggle"><input type="hidden" name="id" value="<?= (int) $o['id'] ?>">
                        <button class="btn btn-sm" type="submit" title="เปิด/ปิดใช้งาน"><?= icon($o['status'] === 'active' ? 'x' : 'check') ?></button></form>
                </td>
            </tr>
        <?php endforeach; ?>
        <?php if (!$orders): ?><tr><td colspan="7" class="empty">ยังไม่มีคำสั่งแต่งตั้ง</td></tr><?php endif; ?>
        </tbody>
    </table></div>
</div>

<dialog class="modal" id="dlg-report">
    <form method="post" enctype="multipart/form-data">
        <div class="modal-head"><h3>อัปโหลดรายงานสรุปการประชุม</h3><button class="modal-x" type="button" data-close>×</button></div>
        <div class="modal-body">
            <?= csrf_field() ?><input type="hidden" name="action" value="upload_report"><input type="hidden" name="id">
            <label>ไฟล์ PDF (ไม่เกิน 10 MB) <input type="file" name="report_file" accept="application/pdf" required></label>
        </div>
        <div class="modal-foot"><button class="btn" type="button" data-close>ยกเลิก</button><button class="btn btn-primary" type="submit"><?= icon('upload') ?> อัปโหลด</button></div>
    </form>
</dialog>
<?php page_footer();
