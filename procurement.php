<?php
require __DIR__ . '/inc/bootstrap.php';
require_login();
$pdo = db();
$officer = is_officer();
$seeAll = has_role('admin', 'supply_officer', 'director', 'department_head');

function proc_restore_assets($procId, $status)
{
    $st = db()->prepare('SELECT asset_id FROM procurement_items WHERE procurement_id = ? AND asset_id IS NOT NULL');
    $st->execute([$procId]);
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $aid) {
        db()->prepare("UPDATE assets SET status = ? WHERE id = ? AND status = 'damaged'")->execute([$status, $aid]);
    }
}

// ---------- ปรับสถานะ ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && post('action') === 'status') {
    if (!$officer) {
        flash('error', 'เฉพาะเจ้าหน้าที่พัสดุเท่านั้นที่ปรับสถานะได้');
        redirect('procurement.php');
    }
    $id = (int) post('id');
    $status = post('status');
    $st = $pdo->prepare('SELECT * FROM procurements WHERE id = ?');
    $st->execute([$id]);
    $p = $st->fetch();
    if (!$p || !isset(procurement_statuses()[$status])) {
        flash('error', 'ข้อมูลไม่ถูกต้อง');
        redirect('procurement.php');
    }
    $sets = ['status = ?'];
    $vals = [$status];
    if (post('note') !== '') { $sets[] = 'repair_detail = ?'; $vals[] = mb_substr(post('note'), 0, 3000); }
    if (post('receipt_no') !== '') { $sets[] = 'receipt_no = ?'; $vals[] = mb_substr(post('receipt_no'), 0, 50); }
    if (date_or_null(post('delivery_date'))) { $sets[] = 'delivery_date = ?'; $vals[] = date_or_null(post('delivery_date')); }
    $vals[] = $id;
    $pdo->prepare('UPDATE procurements SET ' . implode(', ', $sets) . ' WHERE id = ?')->execute($vals);
    if ($p['type'] === 'repair' && in_array($status, ['completed', 'cancelled'], true)) {
        proc_restore_assets($id, 'active');
    }
    notify($p['requester_id'], 'อัปเดตรายการจัดซื้อ/จัดจ้าง', "{$p['doc_no']} — " . procurement_statuses()[$status][0], 'procurement_form.php?view=' . $id);
    log_activity(uid(), 'procurement_status', "ปรับสถานะ {$p['doc_no']} เป็น " . procurement_statuses()[$status][0]);
    flash('success', 'บันทึกสถานะแล้ว');
    redirect('procurement.php', array_filter(['type' => post('type_f'), 'status' => post('status_f')]));
}

// ---------- ลบ ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && post('action') === 'delete') {
    $id = (int) post('id');
    $st = $pdo->prepare('SELECT * FROM procurements WHERE id = ?');
    $st->execute([$id]);
    $p = $st->fetch();
    if ($p && ($officer || ((int) $p['requester_id'] === uid() && in_array($p['status'], ['draft', 'pending'], true)))) {
        if ($p['type'] === 'repair') proc_restore_assets($id, 'active');
        $pdo->prepare('DELETE FROM procurement_items WHERE procurement_id = ?')->execute([$id]);
        $pdo->prepare('DELETE FROM procurements WHERE id = ?')->execute([$id]);
        log_activity(uid(), 'procurement_delete', "ลบรายการ {$p['doc_no']}");
        flash('success', "ลบรายการ {$p['doc_no']} แล้ว");
    } else {
        flash('error', 'ลบรายการนี้ไม่ได้');
    }
    redirect('procurement.php');
}

$type = get('type');
$status = get('status');
$q = mb_substr(get('q'), 0, 100);
$where = [];
$params = [];
if (!$seeAll) { $where[] = 'p.requester_id = ?'; $params[] = uid(); }
if (isset(procurement_types()[$type])) { $where[] = 'p.type = ?'; $params[] = $type; }
if (isset(procurement_statuses()[$status])) { $where[] = 'p.status = ?'; $params[] = $status; }
if ($q !== '') { $where[] = '(p.doc_no LIKE ? OR p.subject LIKE ? OR p.vendor_name LIKE ?)'; array_push($params, "%$q%", "%$q%", "%$q%"); }
$whereSql = $where ? implode(' AND ', $where) : '1=1';

$st = $pdo->prepare("SELECT COUNT(*) FROM procurements p WHERE $whereSql");
$st->execute($params);
$total = (int) $st->fetchColumn();
list($offset, $limit, $page, $pages) = paginate($total, 20);
$st = $pdo->prepare("SELECT p.*, u.full_name AS requester_name FROM procurements p LEFT JOIN users u ON u.id = p.requester_id
    WHERE $whereSql ORDER BY p.doc_date DESC, p.id DESC LIMIT $limit OFFSET $offset");
$st->execute($params);
$rows = $st->fetchAll();

$sum = $pdo->prepare("SELECT COALESCE(SUM(total_amount),0) FROM procurements p WHERE $whereSql AND p.status <> 'cancelled'");
$sum->execute($params);

page_header('จัดซื้อ / จัดจ้าง', 'procurement');
?>
<div class="page-actions">
    <a class="btn btn-primary" href="<?= e(url('procurement_form.php', ['type' => 'repair'])) ?>"><?= icon('wrench') ?> ขออนุมัติซ่อม</a>
    <a class="btn btn-primary" href="<?= e(url('procurement_form.php', ['type' => 'credit'])) ?>"><?= icon('cart') ?> ขอซื้อ (เครดิต)</a>
    <a class="btn btn-primary" href="<?= e(url('procurement_form.php', ['type' => 'cash'])) ?>"><?= icon('cart') ?> ขอซื้อ (เงินสด)</a>
    <span class="spacer"></span>
    <span class="muted">ยอดรวม (ไม่รวมที่ยกเลิก): <b><?= money($sum->fetchColumn()) ?></b> บาท</span>
</div>

<div class="card">
    <form class="toolbar" method="get">
        <label class="grow">ค้นหา <input type="search" name="q" value="<?= e($q) ?>" placeholder="เลขที่หนังสือ, เรื่อง, ร้านค้า"></label>
        <label>ประเภท <select name="type" data-autosubmit><?= options(procurement_types(), $type, 'ทั้งหมด') ?></select></label>
        <label>สถานะ <select name="status" data-autosubmit><?= options(array_map(function ($s) { return $s[0]; }, procurement_statuses()), $status, 'ทั้งหมด') ?></select></label>
        <button class="btn btn-primary" type="submit"><?= icon('search') ?></button>
    </form>
    <div class="table-wrap"><table>
        <thead><tr><th>เลขที่หนังสือ</th><th>วันที่</th><th>ประเภท</th><th>เรื่อง</th><th class="hide-sm">ผู้ขอ</th><th class="num">จำนวนเงิน</th><th>สถานะ</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($rows as $r): ?>
            <tr>
                <td class="code"><a href="<?= e(url('procurement_form.php', ['view' => $r['id']])) ?>"><?= e($r['doc_no']) ?></a></td>
                <td><?= e(thai_date($r['doc_date'])) ?></td>
                <td><?= e(procurement_types()[$r['type']] ?? $r['type']) ?></td>
                <td><?= e($r['subject']) ?><?php if ($r['vendor_name']): ?><span class="sub"><?= e($r['vendor_name']) ?></span><?php endif; ?></td>
                <td class="hide-sm"><?= e($r['requester_name']) ?></td>
                <td class="num"><?= money($r['total_amount']) ?></td>
                <td><?= status_badge(procurement_statuses(), $r['status']) ?></td>
                <td class="actions">
                    <a class="btn btn-sm" href="<?= e(url('procurement_print.php', ['id' => $r['id']])) ?>" title="พิมพ์เอกสาร Word"><?= icon('printer') ?></a>
                    <a class="btn btn-sm" href="<?= e(url('procurement_form.php', ['view' => $r['id']])) ?>" title="รายละเอียด"><?= icon('eye') ?></a>
                    <?php if ($officer): ?>
                        <button class="btn btn-sm" type="button" data-open="dlg-status" data-title="ปรับสถานะ: <?= e($r['doc_no']) ?>"
                            data-fill='<?= e(json_encode(['id' => (int) $r['id'], 'status' => $r['status'], 'receipt_no' => $r['receipt_no'], 'delivery_date' => $r['delivery_date'], 'note' => $r['repair_detail']], JSON_UNESCAPED_UNICODE)) ?>'><?= icon('check') ?> สถานะ</button>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        <?php if (!$rows): ?><tr><td colspan="8" class="empty">ยังไม่มีรายการ</td></tr><?php endif; ?>
        </tbody>
    </table></div>
    <?= pager_html($page, $pages, $total) ?>
</div>

<?php if ($officer): ?>
<dialog class="modal" id="dlg-status">
    <form method="post">
        <div class="modal-head"><h3>ปรับสถานะ</h3><button class="modal-x" type="button" data-close>×</button></div>
        <div class="modal-body">
            <?= csrf_field() ?><input type="hidden" name="action" value="status"><input type="hidden" name="id">
            <input type="hidden" name="type_f" value="<?= e($type) ?>"><input type="hidden" name="status_f" value="<?= e($status) ?>">
            <div class="form-grid">
                <label class="full">สถานะ <select name="status"><?= options(array_map(function ($s) { return $s[0]; }, procurement_statuses())) ?></select></label>
                <label>เลขที่ใบเสร็จ / ใบส่งของ <input name="receipt_no" maxlength="50"></label>
                <label>วันที่รับของ / ส่งมอบ <input type="date" name="delivery_date"></label>
                <label class="full">บันทึกผล (การซ่อม/จัดซื้อ) <textarea name="note" rows="3"></textarea></label>
            </div>
            <p class="hint">งานซ่อม: เมื่อสถานะเป็น "เสร็จสิ้น" หรือ "ยกเลิก" ครุภัณฑ์ที่เกี่ยวข้องจะกลับเป็น "ใช้งานปกติ" อัตโนมัติ</p>
        </div>
        <div class="modal-foot"><button class="btn" type="button" data-close>ยกเลิก</button><button class="btn btn-primary" type="submit">บันทึก</button></div>
    </form>
</dialog>
<?php endif; ?>
<?php page_footer();
