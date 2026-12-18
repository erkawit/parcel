<?php
require __DIR__ . '/inc/bootstrap.php';
require_login();
$pdo = db();

$id = (int) get('id');
if (!can_view_asset($id)) {
    flash('error', 'ไม่พบครุภัณฑ์ หรือคุณไม่มีสิทธิ์ดูรายการนี้');
    redirect(can_manage_assets() ? 'assets.php' : 'my_assets.php');
}
$st = $pdo->prepare('SELECT a.*, c.name AS category_name, h.full_name AS holder_name, h.department AS holder_dept
    FROM assets a LEFT JOIN asset_categories c ON c.id = a.category_id LEFT JOIN users h ON h.id = a.holder_id WHERE a.id = ?');
$st->execute([$id]);
$a = $st->fetch();

$tr = $pdo->prepare('SELECT t.*, f.full_name AS from_name, tu.full_name AS to_name FROM transfer_requests t
    LEFT JOIN users f ON f.id = t.from_user_id LEFT JOIN users tu ON tu.id = t.to_user_id WHERE t.asset_id = ? ORDER BY t.created_at DESC LIMIT 20');
$tr->execute([$id]);
$transfers = $tr->fetchAll();

$sr = $pdo->prepare('SELECT r.*, u.full_name FROM service_requests r LEFT JOIN users u ON u.id = r.user_id WHERE r.asset_id = ? ORDER BY r.created_at DESC LIMIT 20');
$sr->execute([$id]);
$requests = $sr->fetchAll();

$ir = $pdo->prepare('SELECT i.*, p.name AS project_name, p.fiscal_year, u.full_name AS inspector FROM inspection_items i
    JOIN inspection_projects p ON p.id = i.project_id LEFT JOIN users u ON u.id = i.inspected_by WHERE i.asset_id = ? ORDER BY p.fiscal_year DESC');
$ir->execute([$id]);
$inspections = $ir->fetchAll();

page_header($a['asset_code'], can_manage_assets() ? 'assets' : 'my_assets', 'รายละเอียดครุภัณฑ์');
?>
<div class="page-actions">
    <a class="btn" href="<?= e(url(can_manage_assets() || has_role('department_head') ? 'assets.php' : 'my_assets.php')) ?>">‹ กลับ</a>
    <?php if (can_manage_assets()): ?>
        <a class="btn btn-primary" href="<?= e(url('asset_form.php', ['id' => $id])) ?>"><?= icon('edit') ?> แก้ไข</a>
    <?php endif; ?>
    <?php if ((int) $a['holder_id'] === uid()): ?>
        <a class="btn" href="<?= e(url('requests.php', ['new' => 'repair', 'asset_id' => $id])) ?>"><?= icon('wrench') ?> แจ้งซ่อม</a>
        <a class="btn" href="<?= e(url('transfer.php', ['new' => 1, 'asset_id' => $id])) ?>"><?= icon('swap') ?> ขอโอนย้าย</a>
    <?php endif; ?>
    <button class="btn" type="button" data-print><?= icon('printer') ?> พิมพ์</button>
</div>

<div class="grid-2">
    <div class="card">
        <?= card_head('ข้อมูลครุภัณฑ์', status_badge(asset_statuses(), $a['status'])) ?>
        <dl class="dl">
            <dt>รหัสครุภัณฑ์</dt><dd><b><?= e($a['asset_code']) ?></b></dd>
            <dt>ชื่อครุภัณฑ์</dt><dd><?= e($a['name']) ?></dd>
            <dt>หมวดหมู่</dt><dd><?= e($a['category_name'] ?: '-') ?></dd>
            <dt>ยี่ห้อ / รุ่น</dt><dd><?= e(trim($a['brand'] . ' ' . $a['model']) ?: '-') ?></dd>
            <dt>Serial</dt><dd><?= e($a['serial_number'] ?: '-') ?></dd>
            <dt>วันที่จัดซื้อ</dt><dd><?= e(thai_date($a['purchase_date'])) ?></dd>
            <dt>ราคา</dt><dd><?= money($a['purchase_price']) ?> บาท</dd>
            <dt>หมดประกัน</dt><dd><?= e(thai_date($a['warranty_expire'])) ?></dd>
            <dt>ผู้ถือครอง</dt><dd><?= e($a['holder_name'] ? $a['holder_name'] . ($a['holder_dept'] ? ' · ' . $a['holder_dept'] : '') : 'อยู่ที่งานพัสดุ') ?></dd>
            <dt>ที่ตั้ง</dt><dd><?= e(implode(' · ', array_filter([$a['location'], $a['building'] ? 'อาคาร ' . $a['building'] : '', $a['floor'] ? 'ชั้น ' . $a['floor'] : '', $a['room'] ? 'ห้อง ' . $a['room'] : ''])) ?: '-') ?></dd>
            <?php if ($a['description']): ?><dt>รายละเอียด</dt><dd><?= nl2br(e($a['description'])) ?></dd><?php endif; ?>
            <?php if ($a['notes']): ?><dt>หมายเหตุ</dt><dd><?= nl2br(e($a['notes'])) ?></dd><?php endif; ?>
            <dt>ปรับปรุงล่าสุด</dt><dd class="muted"><?= e(thai_date($a['updated_at'], true)) ?></dd>
        </dl>
    </div>
    <div class="card">
        <?= card_head('รูปครุภัณฑ์') ?>
        <?php if ($a['image']): ?>
            <a href="<?= e(file_url($a['image'])) ?>" target="_blank" rel="noopener"><img class="photo" src="<?= e(file_url($a['image'])) ?>" alt="<?= e($a['name']) ?>"></a>
        <?php else: ?>
            <div class="photo-empty"><?= icon('image') ?>&nbsp;ยังไม่มีรูป</div>
        <?php endif; ?>
    </div>
</div>

<div class="card">
    <?= card_head('ประวัติการโอนย้าย') ?>
    <?php if (!$transfers): ?><div class="empty">ยังไม่มีประวัติ</div><?php else: ?>
    <div class="table-wrap"><table>
        <thead><tr><th>วันที่</th><th>ประเภท</th><th>จาก</th><th>ถึง</th><th>สถานะ</th></tr></thead>
        <tbody><?php foreach ($transfers as $t): ?>
            <tr><td><?= e(thai_date($t['created_at'])) ?></td><td><?= e(transfer_types()[$t['transfer_type']] ?? $t['transfer_type']) ?></td>
                <td><?= e($t['from_name']) ?></td><td><?= e($t['to_name'] ?: ($t['transfer_type'] === 'supply' ? 'งานพัสดุ' : '-')) ?></td>
                <td><?= status_badge(transfer_statuses(), $t['status']) ?></td></tr>
        <?php endforeach; ?></tbody>
    </table></div>
    <?php endif; ?>
</div>

<div class="grid-2" style="margin-top:16px">
    <div class="card">
        <?= card_head('ประวัติแจ้งซ่อม / ขอซื้อ') ?>
        <?php if (!$requests): ?><div class="empty">ยังไม่มีประวัติ</div><?php else: ?>
        <div class="table-wrap"><table><tbody>
            <?php foreach ($requests as $r): ?>
                <tr><td><a href="<?= e(url('request_view.php', ['id' => $r['id']])) ?>">#<?= (int) $r['id'] ?></a></td>
                    <td><?= e(thai_date($r['created_at'])) ?><span class="sub"><?= e($r['full_name']) ?></span></td>
                    <td><?= status_badge(request_statuses(), $r['status']) ?></td></tr>
            <?php endforeach; ?>
        </tbody></table></div>
        <?php endif; ?>
    </div>
    <div class="card">
        <?= card_head('ผลการตรวจสอบประจำปี') ?>
        <?php if (!$inspections): ?><div class="empty">ยังไม่มีประวัติ</div><?php else: ?>
        <div class="table-wrap"><table><tbody>
            <?php foreach ($inspections as $i): ?>
                <tr><td>ปีงบ <?= e($i['fiscal_year']) ?><span class="sub"><?= e($i['project_name']) ?></span></td>
                    <td><?= status_badge(inspection_item_statuses(), $i['status']) ?><span class="sub"><?= e($i['inspector'] ?: '') ?></span></td></tr>
            <?php endforeach; ?>
        </tbody></table></div>
        <?php endif; ?>
    </div>
</div>
<?php page_footer();
