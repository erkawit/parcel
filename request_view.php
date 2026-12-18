<?php
require __DIR__ . '/inc/bootstrap.php';
require __DIR__ . '/inc/upload.php';
require_login();
$pdo = db();

$id = (int) get('id', post('id'));
$st = $pdo->prepare('SELECT r.*, u.full_name, u.department, u.position, a.asset_code, a.id AS aid FROM service_requests r
    LEFT JOIN users u ON u.id = r.user_id LEFT JOIN assets a ON a.id = r.asset_id WHERE r.id = ?');
$st->execute([$id]);
$r = $st->fetch();
$isOwner = $r && (int) $r['user_id'] === uid();
if (!$r || (!$isOwner && !can_update_requests())) {
    flash('error', 'ไม่พบคำขอ หรือคุณไม่มีสิทธิ์ดูรายการนี้');
    redirect('requests.php');
}
$images = $r['result_images'] ? (json_decode($r['result_images'], true) ?: []) : [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = post('action');

    // ลบคำขอ (เจ้าของ ขณะยังรอตรวจสอบ / ผู้ดูแลระบบ)
    if ($action === 'delete') {
        if (!(($isOwner && $r['status'] === 'pending') || has_role('admin'))) {
            flash('error', 'ลบได้เฉพาะคำขอที่ยังรอตรวจสอบ');
            redirect('request_view.php', ['id' => $id]);
        }
        $pdo->prepare('DELETE FROM service_requests WHERE id = ?')->execute([$id]);
        foreach ($images as $img) delete_upload($img);
        log_activity(uid(), 'request_delete', "ลบคำขอ #$id");
        flash('success', "ลบคำขอ #$id แล้ว");
        redirect('requests.php');
    }

    // ปรับสถานะ + แนบรูปผลการดำเนินงาน
    if ($action === 'update_status' && can_update_requests()) {
        $status = post('status');
        if (!isset(request_statuses()[$status])) {
            flash('error', 'สถานะไม่ถูกต้อง');
            redirect('request_view.php', ['id' => $id]);
        }
        $note = mb_substr(post('admin_note'), 0, 3000);
        $added = [];
        $err = null;
        if (!empty($_FILES['result_images']['name']) && is_array($_FILES['result_images']['name'])) {
            $files = $_FILES['result_images'];
            $n = count($files['name']);
            if (count($images) + $n > 8) {
                $err = 'แนบรูปได้สูงสุด 8 รูปต่อคำขอ';
            } else {
                for ($i = 0; $i < $n; $i++) {
                    if ($files['error'][$i] === UPLOAD_ERR_NO_FILE) continue;
                    try {
                        $added[] = save_image_upload([
                            'name' => $files['name'][$i], 'type' => $files['type'][$i], 'tmp_name' => $files['tmp_name'][$i],
                            'error' => $files['error'][$i], 'size' => $files['size'][$i],
                        ], 'tracking_reports', 5242880, 1600);
                    } catch (UploadError $e) {
                        $err = 'รูปที่ ' . ($i + 1) . ': ' . $e->getMessage();
                        break;
                    }
                }
            }
        }
        if ($err) {
            foreach ($added as $p) delete_upload($p);
            flash('error', $err);
            redirect('request_view.php', ['id' => $id]);
        }
        $all = array_merge($images, $added);
        $me = current_user();
        $pdo->prepare('UPDATE service_requests SET status = ?, admin_note = ?, result_images = ?, reporter_name = ? WHERE id = ?')
            ->execute([$status, $note ?: null, $all ? json_encode($all, JSON_UNESCAPED_SLASHES) : null, $me['full_name'], $id]);
        log_activity(uid(), 'request_status', "ปรับสถานะคำขอ #$id เป็น " . request_statuses()[$status][0]);

        if ($status !== $r['status']) {
            $label = request_statuses()[$status][0];
            notify($r['user_id'], "คำขอ #$id: $label", "{$r['asset_name']} — $label" . ($note ? " ($note)" : ''), 'request_view.php?id=' . $id, $status === 'rejected' ? 'danger' : 'success');
            $typeTh = $r['request_type'] === 'repair' ? '🛠 แจ้งซ่อม' : '🛒 ขอซื้อ';
            telegram_notify_user($r['user_id'], 'service', "<b>$typeTh #$id</b>\nรายการ: <b>" . tg($r['asset_name']) . "</b>\nสถานะ: <b>" . tg($label) . "</b>" . ($note ? "\nหมายเหตุ: " . tg($note) : '') . "\nโดย: " . tg($me['full_name']));
        }
        flash('success', 'บันทึกสถานะเรียบร้อย');
        redirect('request_view.php', ['id' => $id]);
    }

    // ลบรูปผลการดำเนินงาน
    if ($action === 'remove_image' && can_update_requests()) {
        $img = post('image');
        if (in_array($img, $images, true)) {
            $images = array_values(array_diff($images, [$img]));
            $pdo->prepare('UPDATE service_requests SET result_images = ? WHERE id = ?')->execute([$images ? json_encode($images, JSON_UNESCAPED_SLASHES) : null, $id]);
            delete_upload($img);
            flash('success', 'ลบรูปแล้ว');
        }
        redirect('request_view.php', ['id' => $id]);
    }
}

$unit = null;
if ($r['type_asset']) {
    try {
        $s = $pdo->prepare('SELECT type_volume FROM type_volume WHERE id = ?');
        $s->execute([$r['type_asset']]);
        $unit = $s->fetchColumn();
    } catch (Throwable $e) { /* ignore */ }
}
$isRepair = $r['request_type'] === 'repair';

page_header(($isRepair ? 'แจ้งซ่อม' : 'ขอซื้อ') . ' #' . $id, 'requests', 'รายละเอียดคำขอ');
?>
<div class="page-actions">
    <a class="btn" href="<?= e(url('requests.php', can_update_requests() && !$isOwner ? ['tab' => 'manage'] : [])) ?>">‹ กลับ</a>
    <a class="btn btn-primary" href="<?= e(url('request_doc.php', ['id' => $id])) ?>"><?= icon('download') ?> ดาวน์โหลดบันทึกข้อความ (Word)</a>
    <?php if (($isOwner || has_role('admin')) && $r['status'] === 'pending'): ?>
        <a class="btn" href="<?= e(url('requests.php', ['edit' => $id])) ?>"><?= icon('edit') ?> แก้ไข</a>
    <?php endif; ?>
    <?php if (($isOwner && $r['status'] === 'pending') || has_role('admin')): ?>
        <form method="post" class="inline" data-confirm="ลบคำขอ #<?= $id ?> ใช่หรือไม่?" data-confirm-ok="ลบ" data-danger>
            <?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= $id ?>">
            <button class="btn btn-danger" type="submit"><?= icon('trash') ?> ลบ</button>
        </form>
    <?php endif; ?>
</div>

<div class="grid-2">
    <div class="card">
        <?= card_head('ข้อมูลคำขอ', status_badge(request_statuses(), $r['status'])) ?>
        <dl class="dl">
            <dt>เลขที่</dt><dd>#<?= $id ?></dd>
            <dt>ประเภท</dt><dd><?= $isRepair ? 'แจ้งซ่อมครุภัณฑ์' : 'ขอซื้อวัสดุ/ครุภัณฑ์' ?></dd>
            <dt>รายการ</dt><dd><?= e($r['asset_name']) ?>
                <?php if ($r['aid']): ?><br><a href="<?= e(url('asset_view.php', ['id' => $r['aid']])) ?>"><?= e($r['asset_code']) ?></a><?php endif; ?></dd>
            <?php if ($r['asset_description']): ?><dt>รายละเอียด/สเปก</dt><dd><?= e($r['asset_description']) ?></dd><?php endif; ?>
            <dt><?= $isRepair ? 'อาการชำรุด' : 'เหตุผลความจำเป็น' ?></dt><dd><?= nl2br(e($r['details'])) ?></dd>
            <?php if (!$isRepair): ?>
                <dt>จำนวน</dt><dd><?= e($r['asset_volume']) ?> <?= e($unit) ?></dd>
                <?php if ($r['details_buy']): ?><dt>เพิ่มเติม</dt><dd><?= nl2br(e($r['details_buy'])) ?></dd><?php endif; ?>
            <?php endif; ?>
            <dt>ผู้แจ้ง</dt><dd><?= e($r['full_name']) ?><?= $r['department'] ? ' · ' . e($r['department']) : '' ?></dd>
            <dt>วันที่แจ้ง</dt><dd><?= e(thai_date($r['created_at'], true)) ?></dd>
            <dt>ปรับปรุงล่าสุด</dt><dd><?= e(thai_date($r['updated_at'], true)) ?></dd>
        </dl>
    </div>

    <div class="card">
        <?= card_head('ผลการดำเนินงาน') ?>
        <?php if ($r['admin_note']): ?><div class="note" style="margin-bottom:12px"><?= nl2br(e($r['admin_note'])) ?><?php if ($r['reporter_name']): ?><br><span class="muted small">— <?= e($r['reporter_name']) ?></span><?php endif; ?></div><?php endif; ?>
        <?php if ($images): ?>
            <div class="gallery" style="margin-bottom:12px">
                <?php foreach ($images as $img): ?>
                    <div>
                        <a href="<?= e(file_url($img)) ?>" target="_blank" rel="noopener"><img src="<?= e(file_url($img)) ?>" alt="รูปผลการดำเนินงาน"></a>
                        <?php if (can_update_requests()): ?>
                        <form method="post" data-confirm="ลบรูปนี้?" data-danger style="text-align:center">
                            <?= csrf_field() ?><input type="hidden" name="action" value="remove_image"><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="image" value="<?= e($img) ?>">
                            <button class="btn btn-sm btn-danger" type="submit"><?= icon('trash') ?></button>
                        </form>
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
        <?php if (!$r['admin_note'] && !$images): ?><div class="empty">ยังไม่มีการบันทึกผล</div><?php endif; ?>

        <?php if (can_update_requests()): ?>
        <form method="post" enctype="multipart/form-data" style="border-top:1px solid var(--line);padding-top:14px">
            <?= csrf_field() ?><input type="hidden" name="action" value="update_status"><input type="hidden" name="id" value="<?= $id ?>">
            <div class="form-grid">
                <label>สถานะ
                    <select name="status"><?= options(array_map(function ($s) { return $s[0]; }, request_statuses()), $r['status']) ?></select>
                </label>
                <label>แนบรูปผลงาน (ไม่บังคับ)
                    <input type="file" name="result_images[]" accept="image/jpeg,image/png,image/webp" multiple>
                </label>
                <label class="full">บันทึก/หมายเหตุ (ผู้แจ้งจะเห็นข้อความนี้)
                    <textarea name="admin_note" rows="3"><?= e($r['admin_note']) ?></textarea>
                </label>
            </div>
            <div class="form-actions"><button class="btn btn-primary" type="submit"><?= icon('check') ?> บันทึกสถานะ</button></div>
        </form>
        <?php endif; ?>
    </div>
</div>
<?php page_footer();
