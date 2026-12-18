<?php
require __DIR__ . '/inc/bootstrap.php';
require __DIR__ . '/inc/upload.php';
require_login();
$pdo = db();
$officer = is_officer();

$pid = (int) get('project', post('project'));
$st = $pdo->prepare('SELECT * FROM inspection_projects WHERE id = ?');
$st->execute([$pid]);
$project = $st->fetch();
if (!$project) {
    flash('error', 'ไม่พบโครงการ');
    redirect('inspection.php');
}

// เงื่อนไขรายการที่ผู้ใช้นี้ตรวจได้
$scopeSql = $officer ? '1=1' : '(ii.assigned_to = ? OR EXISTS (SELECT 1 FROM inspection_group_members gm WHERE gm.group_id = ii.group_id AND gm.user_id = ?))';
$scopeParams = $officer ? [] : [uid(), uid()];
$open = $project['status'] === 'in_progress';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = post('action');
    $qs = array_filter(['project' => $pid, 'f' => post('f'), 'q' => post('q'), 'page' => post('page')]);

    if ($action === 'check') {
        if (!$open && !$officer) {
            flash('error', 'โครงการนี้ไม่ได้อยู่ระหว่างการตรวจสอบ');
            redirect('inspection_check.php', $qs);
        }
        $itemId = (int) post('item_id');
        $status = post('status');
        $chk = $pdo->prepare("SELECT ii.id, ii.photo, a.asset_code FROM inspection_items ii JOIN assets a ON a.id = ii.asset_id WHERE ii.id = ? AND ii.project_id = ? AND $scopeSql");
        $chk->execute(array_merge([$itemId, $pid], $scopeParams));
        $item = $chk->fetch();
        if (!$item || !isset(inspection_item_statuses()[$status])) {
            flash('error', 'ไม่สามารถบันทึกรายการนี้ได้');
            redirect('inspection_check.php', $qs);
        }
        $photo = null;
        if (upload_present('photo')) {
            try {
                $photo = save_image_upload($_FILES['photo'], 'inspection_photos', 5242880, 1280);
            } catch (UploadError $e) {
                flash('error', 'รูปภาพ: ' . $e->getMessage());
                redirect('inspection_check.php', $qs);
            }
        }
        $sql = 'UPDATE inspection_items SET status = ?, note = ?, inspected_at = ' . ($status === 'pending' ? 'NULL' : 'NOW()') . ', inspected_by = ?' . ($photo ? ', photo = ?' : '') . ' WHERE id = ?';
        $vals = [$status, mb_substr(post('note'), 0, 1000) ?: null, $status === 'pending' ? null : uid()];
        if ($photo) $vals[] = $photo;
        $vals[] = $itemId;
        $pdo->prepare($sql)->execute($vals);
        if ($photo && $item['photo']) delete_upload($item['photo']);
        flash('success', "บันทึกผล {$item['asset_code']}: " . inspection_item_statuses()[$status][0]);
        redirect('inspection_check.php', $qs);
    }

    if ($action === 'report') {
        if (!upload_present('report_file')) {
            flash('error', 'กรุณาเลือกไฟล์ PDF');
            redirect('inspection_check.php', $qs);
        }
        try {
            $path = save_pdf_upload($_FILES['report_file'], 'inspection_reports');
        } catch (UploadError $e) {
            flash('error', $e->getMessage());
            redirect('inspection_check.php', $qs);
        }
        $pdo->prepare('INSERT INTO inspection_reports (project_id, user_id, file_path, comment) VALUES (?, ?, ?, ?)')->execute([$pid, uid(), $path, mb_substr(post('comment'), 0, 1000) ?: null]);
        notify_officers('กรรมการส่งรายงานการตรวจสอบ', current_user()['full_name'] . ' ส่งรายงาน ' . $project['name'], 'inspection_project.php?id=' . $pid);
        flash('success', 'ส่งรายงานเรียบร้อย');
        redirect('inspection_check.php', $qs);
    }
}

$f = get('f', 'pending');
$q = mb_substr(get('q'), 0, 100);
$w = ["ii.project_id = ?", $scopeSql];
$p = array_merge([$pid], $scopeParams);
if ($f === 'pending') $w[] = "ii.status = 'pending'";
elseif ($f === 'done') $w[] = "ii.status <> 'pending'";
if ($q !== '') { $w[] = '(a.asset_code LIKE ? OR a.name LIKE ? OR a.location LIKE ?)'; array_push($p, "%$q%", "%$q%", "%$q%"); }
$ws = implode(' AND ', $w);

$cnt = $pdo->prepare("SELECT COUNT(*) total, SUM(CASE WHEN ii.status <> 'pending' THEN 1 ELSE 0 END) done FROM inspection_items ii WHERE ii.project_id = ? AND $scopeSql");
$cnt->execute(array_merge([$pid], $scopeParams));
$cnt = $cnt->fetch();

$q2 = $pdo->prepare("SELECT COUNT(*) FROM inspection_items ii JOIN assets a ON a.id = ii.asset_id WHERE $ws");
$q2->execute($p);
$total = (int) $q2->fetchColumn();
list($offset, $limit, $page, $pages) = paginate($total, 20);
$q2 = $pdo->prepare("SELECT ii.*, a.asset_code, a.name, a.location, a.image, h.full_name AS holder FROM inspection_items ii JOIN assets a ON a.id = ii.asset_id
    LEFT JOIN users h ON h.id = a.holder_id WHERE $ws ORDER BY a.location, a.asset_code LIMIT $limit OFFSET $offset");
$q2->execute($p);
$items = $q2->fetchAll();

page_header('บันทึกผลการตรวจสอบ', 'inspection', $project['name']);
$pct = $cnt['total'] ? round($cnt['done'] / $cnt['total'] * 100) : 0;
$hidden = function () use ($pid, $f, $q, $page) {
    return csrf_field() . '<input type="hidden" name="project" value="' . $pid . '"><input type="hidden" name="f" value="' . e($f) . '"><input type="hidden" name="q" value="' . e($q) . '"><input type="hidden" name="page" value="' . (int) $page . '">';
};
?>
<div class="page-actions">
    <a class="btn" href="<?= e(url($officer ? 'inspection_project.php' : 'inspection.php', $officer ? ['id' => $pid] : [])) ?>">‹ กลับ</a>
    <?= status_badge(inspection_project_statuses(), $project['status']) ?>
    <span class="spacer"></span>
    <button class="btn" type="button" data-open="dlg-report"><?= icon('upload') ?> ส่งรายงาน (PDF)</button>
</div>
<?php if (!$open): ?><div class="note warn" style="margin-bottom:14px">โครงการนี้ยังไม่เปิดให้บันทึกผล (สถานะ: <?= e(inspection_project_statuses()[$project['status']][0] ?? $project['status']) ?>)</div><?php endif; ?>

<div class="card">
    <div class="btn-row" style="margin-bottom:6px"><b>ความคืบหน้าของฉัน</b><span class="spacer"></span><span><?= (int) $cnt['done'] ?> / <?= (int) $cnt['total'] ?> รายการ (<?= $pct ?>%)</span></div>
    <div class="progress"><span style="width:<?= $pct ?>%"></span></div>
</div>

<div class="tabs" style="margin-top:16px">
    <?php foreach (['pending' => 'ยังไม่ตรวจ', 'done' => 'ตรวจแล้ว', 'all' => 'ทั้งหมด'] as $k => $label): ?>
        <a class="<?= $f === $k ? 'active' : '' ?>" href="<?= e(url('inspection_check.php', ['project' => $pid, 'f' => $k])) ?>"><?= e($label) ?></a>
    <?php endforeach; ?>
</div>

<div class="card">
    <form class="toolbar" method="get">
        <input type="hidden" name="project" value="<?= $pid ?>"><input type="hidden" name="f" value="<?= e($f) ?>">
        <label class="grow">ค้นหา<input type="search" name="q" value="<?= e($q) ?>" placeholder="รหัส, ชื่อ, ที่ตั้ง"></label>
        <button class="btn btn-primary" type="submit"><?= icon('search') ?></button>
    </form>
    <div class="table-wrap"><table>
        <thead><tr><th>ครุภัณฑ์</th><th class="hide-sm">ที่ตั้ง / ผู้ถือครอง</th><th>ผลการตรวจ</th></tr></thead>
        <tbody>
        <?php foreach ($items as $it): ?>
            <tr>
                <td style="min-width:200px"><b><?= e($it['asset_code']) ?></b><span class="sub"><?= e($it['name']) ?></span>
                    <?php if ($it['image']): ?><a href="<?= e(file_url($it['image'])) ?>" target="_blank" rel="noopener" class="small">ดูรูปทะเบียน</a><?php endif; ?></td>
                <td class="hide-sm"><?= e($it['location'] ?: '-') ?><span class="sub"><?= e($it['holder'] ?: '') ?></span></td>
                <td>
                    <form method="post" enctype="multipart/form-data" data-no-lock>
                        <?= $hidden() ?><input type="hidden" name="action" value="check"><input type="hidden" name="item_id" value="<?= (int) $it['id'] ?>">
                        <div class="btn-row">
                            <?php if ($it['status'] !== 'pending'): ?><?= status_badge(inspection_item_statuses(), $it['status']) ?><?php endif; ?>
                            <button class="btn btn-sm btn-ok" name="status" value="normal" <?= $open || $officer ? '' : 'disabled' ?>>ปกติ</button>
                            <button class="btn btn-sm" name="status" value="damaged" <?= $open || $officer ? '' : 'disabled' ?>>ชำรุด</button>
                            <button class="btn btn-sm" name="status" value="deteriorated" <?= $open || $officer ? '' : 'disabled' ?>>เสื่อมสภาพ</button>
                            <button class="btn btn-sm btn-danger" name="status" value="not_found" <?= $open || $officer ? '' : 'disabled' ?>>ไม่พบ</button>
                        </div>
                        <div class="btn-row" style="margin-top:6px;flex-wrap:nowrap">
                            <input name="note" value="<?= e($it['note']) ?>" placeholder="หมายเหตุ (ถ้ามี)" maxlength="1000" style="min-height:30px;padding:3px 8px">
                            <input type="file" name="photo" accept="image/*" capture="environment" title="แนบรูป" style="max-width:170px;min-height:30px;padding:2px">
                            <?php if ($it['photo']): ?><a href="<?= e(file_url($it['photo'])) ?>" target="_blank" rel="noopener" title="รูปที่แนบ"><?= icon('image') ?></a><?php endif; ?>
                        </div>
                    </form>
                </td>
            </tr>
        <?php endforeach; ?>
        <?php if (!$items): ?><tr><td colspan="3" class="empty"><?= $f === 'pending' ? 'ตรวจครบทุกรายการแล้ว 🎉' : 'ไม่มีรายการ' ?></td></tr><?php endif; ?>
        </tbody>
    </table></div>
    <?= pager_html($page, $pages, $total) ?>
</div>

<dialog class="modal" id="dlg-report">
    <form method="post" enctype="multipart/form-data">
        <div class="modal-head"><h3>ส่งรายงานผลการตรวจสอบ</h3><button class="modal-x" type="button" data-close>×</button></div>
        <div class="modal-body">
            <?= $hidden() ?><input type="hidden" name="action" value="report">
            <label>ไฟล์รายงาน (PDF ไม่เกิน 10 MB) <span class="req">*</span><input type="file" name="report_file" accept="application/pdf" required></label>
            <label style="margin-top:10px">ข้อความเพิ่มเติม<textarea name="comment" rows="3" maxlength="1000"></textarea></label>
        </div>
        <div class="modal-foot"><button class="btn" type="button" data-close>ยกเลิก</button><button class="btn btn-primary" type="submit"><?= icon('upload') ?> ส่งรายงาน</button></div>
    </form>
</dialog>
<?php page_footer();
