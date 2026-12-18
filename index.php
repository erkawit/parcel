<?php
require __DIR__ . '/inc/bootstrap.php';
require_login();
$u = current_user();
$pdo = db();
$isManager = can_manage_assets();

$one = function ($sql, array $p = []) use ($pdo) {
    $st = $pdo->prepare($sql);
    $st->execute($p);
    return $st->fetchColumn();
};

// ---------- งานที่รอฉันดำเนินการ ----------
$todo = [];
$n = (int) $one("SELECT COUNT(*) FROM transfer_requests WHERE status = 'pending' AND transfer_type = 'user' AND to_user_id = ?", [uid()]);
if ($n) $todo[] = ['swap', "มีครุภัณฑ์รอให้คุณกดรับ $n รายการ", 'transfer.php'];
if (is_officer()) {
    $n = (int) $one("SELECT COUNT(*) FROM transfer_requests WHERE status = 'pending' AND transfer_type IN ('supply','it')");
    if ($n) $todo[] = ['swap', "คำขอคืนพัสดุ/ส่งซ่อม รออนุมัติ $n รายการ", 'transfer.php?tab=approve'];
}
if (can_update_requests()) {
    $n = (int) $one("SELECT COUNT(*) FROM service_requests WHERE status = 'pending'");
    if ($n) $todo[] = ['wrench', "คำขอซ่อม/ขอซื้อใหม่ รอตรวจสอบ $n รายการ", 'requests.php?tab=manage&status=pending'];
}
$n = (int) $one("SELECT COUNT(*) FROM inspection_items ii JOIN inspection_projects p ON p.id = ii.project_id
    LEFT JOIN inspection_group_members gm ON gm.group_id = ii.group_id AND gm.user_id = ?
    WHERE p.status = 'in_progress' AND ii.status = 'pending' AND (ii.assigned_to = ? OR gm.user_id IS NOT NULL)", [uid(), uid()]);
if ($n) $todo[] = ['clipboard', "ครุภัณฑ์ที่คุณต้องตรวจสอบประจำปี $n รายการ", 'inspection.php'];

// ---------- ตัวเลขสรุป ----------
$myAssets = (int) $one('SELECT COUNT(*) FROM assets WHERE holder_id = ?', [uid()]);
$myRequests = (int) $one("SELECT COUNT(*) FROM service_requests WHERE user_id = ? AND status IN ('pending','in_progress','approved')", [uid()]);

if ($isManager) {
    $total = (int) $one('SELECT COUNT(*) FROM assets');
    $active = (int) $one("SELECT COUNT(*) FROM assets WHERE status = 'active'");
    $damaged = (int) $one("SELECT COUNT(*) FROM assets WHERE status = 'damaged'");
    $value = (float) $one("SELECT COALESCE(SUM(purchase_price),0) FROM assets WHERE status NOT IN ('retired','transferred')");
    $byStatus = $pdo->query('SELECT status, COUNT(*) n FROM assets GROUP BY status ORDER BY n DESC')->fetchAll();
    $byCat = $pdo->query("SELECT COALESCE(c.name, 'ไม่ระบุหมวดหมู่') name, COUNT(*) n FROM assets a LEFT JOIN asset_categories c ON c.id = a.category_id GROUP BY c.id, c.name ORDER BY n DESC LIMIT 8")->fetchAll();
}

$recentReq = $pdo->prepare("SELECT r.*, u.full_name FROM service_requests r LEFT JOIN users u ON u.id = r.user_id
    WHERE " . (can_update_requests() ? '1=1' : 'r.user_id = ?') . " ORDER BY r.created_at DESC LIMIT 6");
$recentReq->execute(can_update_requests() ? [] : [uid()]);
$recentReq = $recentReq->fetchAll();

$logs = [];
if (has_role('admin')) {
    $logs = $pdo->query('SELECT l.*, u.full_name FROM activity_logs l LEFT JOIN users u ON u.id = l.user_id ORDER BY l.id DESC LIMIT 8')->fetchAll();
}

page_header('แดชบอร์ด', 'index', 'สวัสดี ' . $u['full_name']);
?>

<div class="grid-4">
    <?php if ($isManager): ?>
        <a class="stat" href="<?= e(url('assets.php')) ?>"><small>ครุภัณฑ์ทั้งหมด</small><b><?= number_format($total) ?></b></a>
        <a class="stat ok" href="<?= e(url('assets.php', ['status' => 'active'])) ?>"><small>ใช้งานปกติ</small><b><?= number_format($active) ?></b></a>
        <a class="stat bad" href="<?= e(url('assets.php', ['status' => 'damaged'])) ?>"><small>ชำรุด / ส่งซ่อม</small><b><?= number_format($damaged) ?></b></a>
        <div class="stat gold"><small>มูลค่ารวม (บาท)</small><b><?= number_format($value) ?></b></div>
    <?php else: ?>
        <a class="stat" href="<?= e(url('my_assets.php')) ?>"><small>ครุภัณฑ์ที่ฉันถือครอง</small><b><?= number_format($myAssets) ?></b></a>
        <a class="stat gold" href="<?= e(url('requests.php')) ?>"><small>คำขอซ่อม/ซื้อ ที่กำลังดำเนินการ</small><b><?= number_format($myRequests) ?></b></a>
        <a class="stat ok" href="<?= e(url('transfer.php')) ?>"><small>งานที่รอฉันดำเนินการ</small><b><?= count($todo) ?></b></a>
        <a class="stat" href="<?= e(url('requests.php', ['new' => 'repair'])) ?>"><small>แจ้งซ่อมครุภัณฑ์</small><b style="font-size:18px;margin-top:10px">+ แจ้งซ่อมใหม่</b></a>
    <?php endif; ?>
</div>

<div class="grid-2" style="margin-top:16px">
    <div class="card">
        <?= card_head('งานที่รอดำเนินการ') ?>
        <?php if (!$todo): ?>
            <div class="empty"><?= icon('check') ?><p>ไม่มีงานค้าง</p></div>
        <?php else: ?>
            <div class="bars">
            <?php foreach ($todo as $t): ?>
                <a class="note" href="<?= e(url($t[2])) ?>" style="display:flex;gap:10px;align-items:center;text-decoration:none"><?= icon($t[0]) ?><span style="flex:1"><?= e($t[1]) ?></span><span>›</span></a>
            <?php endforeach; ?>
            </div>
        <?php endif; ?>
        <div class="btn-row" style="margin-top:14px">
            <a class="btn btn-primary" href="<?= e(url('requests.php', ['new' => 'repair'])) ?>"><?= icon('wrench') ?> แจ้งซ่อม</a>
            <a class="btn" href="<?= e(url('requests.php', ['new' => 'purchase'])) ?>"><?= icon('cart') ?> ขอซื้อ</a>
            <a class="btn" href="<?= e(url('transfer.php', ['new' => 1])) ?>"><?= icon('swap') ?> ขอโอนย้าย</a>
        </div>
    </div>

    <?php if ($isManager): ?>
    <div class="card">
        <?= card_head('ครุภัณฑ์แยกตามหมวดหมู่') ?>
        <?php $max = max(array_merge([1], array_column($byCat, 'n'))); ?>
        <div class="bars">
            <?php foreach ($byCat as $r): ?>
                <div class="bar-row"><span class="lbl" title="<?= e($r['name']) ?>"><?= e($r['name']) ?></span><div class="progress"><span style="width:<?= round($r['n'] / $max * 100) ?>%"></span></div><span class="val"><?= number_format($r['n']) ?></span></div>
            <?php endforeach; ?>
            <?php if (!$byCat): ?><div class="empty">ยังไม่มีข้อมูล</div><?php endif; ?>
        </div>
        <div class="chips" style="margin-top:14px">
            <?php foreach ($byStatus as $r): $s = asset_statuses()[$r['status']] ?? [$r['status'], 'b-muted']; ?>
                <a href="<?= e(url('assets.php', ['status' => $r['status']])) ?>" class="badge <?= e($s[1]) ?>" style="text-decoration:none"><?= e($s[0]) ?> <?= number_format($r['n']) ?></a>
            <?php endforeach; ?>
        </div>
    </div>
    <?php else: ?>
    <div class="card">
        <?= card_head('ครุภัณฑ์ของฉัน', '<a class="btn btn-sm" href="' . e(url('my_assets.php')) . '">ดูทั้งหมด</a>') ?>
        <?php
        $st = $pdo->prepare('SELECT id, asset_code, name, status FROM assets WHERE holder_id = ? ORDER BY asset_code LIMIT 6');
        $st->execute([uid()]);
        $rows = $st->fetchAll();
        ?>
        <?php if (!$rows): ?><div class="empty">ยังไม่มีครุภัณฑ์ในความถือครอง</div><?php else: ?>
        <div class="table-wrap"><table><tbody>
            <?php foreach ($rows as $r): ?>
                <tr><td class="code"><?= e($r['asset_code']) ?></td><td><?= e($r['name']) ?></td><td><?= status_badge(asset_statuses(), $r['status']) ?></td></tr>
            <?php endforeach; ?>
        </tbody></table></div>
        <?php endif; ?>
    </div>
    <?php endif; ?>
</div>

<div class="card">
    <?= card_head(can_update_requests() ? 'คำขอซ่อม/ขอซื้อ ล่าสุด' : 'คำขอซ่อม/ขอซื้อ ของฉัน', '<a class="btn btn-sm" href="' . e(url('requests.php', can_update_requests() ? ['tab' => 'manage'] : [])) . '">ดูทั้งหมด</a>') ?>
    <?php if (!$recentReq): ?><div class="empty">ยังไม่มีคำขอ</div><?php else: ?>
    <div class="table-wrap"><table>
        <thead><tr><th>#</th><th>ประเภท</th><th>รายการ</th><th class="hide-sm">ผู้แจ้ง</th><th>วันที่</th><th>สถานะ</th></tr></thead>
        <tbody>
        <?php foreach ($recentReq as $r): ?>
            <tr>
                <td><a href="<?= e(url('request_view.php', ['id' => $r['id']])) ?>">#<?= (int) $r['id'] ?></a></td>
                <td><?= $r['request_type'] === 'repair' ? badge('แจ้งซ่อม', 'b-warn') : badge('ขอซื้อ', 'b-info') ?></td>
                <td><?= e($r['asset_name']) ?></td>
                <td class="hide-sm"><?= e($r['full_name']) ?></td>
                <td><?= e(thai_date($r['created_at'])) ?></td>
                <td><?= status_badge(request_statuses(), $r['status']) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <?php endif; ?>
</div>

<?php if ($logs): ?>
<div class="card">
    <?= card_head('กิจกรรมล่าสุดในระบบ', '<a class="btn btn-sm" href="' . e(url('logs.php')) . '">ดูทั้งหมด</a>') ?>
    <ul class="timeline">
        <?php foreach ($logs as $l): ?>
            <li><b><?= e($l['full_name'] ?: 'ระบบ') ?></b> — <?= e($l['description']) ?> <span class="muted small">· <?= e(thai_date($l['created_at'], true)) ?></span></li>
        <?php endforeach; ?>
    </ul>
</div>
<?php endif; ?>

<?php page_footer();
