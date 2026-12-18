<?php
require __DIR__ . '/inc/bootstrap.php';
require_login();
$pdo = db();
$officer = is_officer();

if ($_SERVER['REQUEST_METHOD'] === 'POST' && post('action') === 'create' && $officer) {
    $name = mb_substr(post('name'), 0, 255);
    $year = (int) post('fiscal_year');
    if ($name === '' || $year < 2500) {
        flash('error', 'กรุณากรอกชื่อโครงการและปีงบประมาณ');
        redirect('inspection.php', ['new' => 1]);
    }
    $pdo->prepare('INSERT INTO inspection_projects (name, fiscal_year, committee_order_id, start_date, end_date, created_by) VALUES (?, ?, ?, ?, ?, ?)')
        ->execute([$name, $year, int_or_null(post('committee_order_id')), date_or_null(post('start_date')), date_or_null(post('end_date')), uid()]);
    $id = (int) $pdo->lastInsertId();
    log_activity(uid(), 'inspection_create', "สร้างโครงการตรวจสอบ $name");
    flash('success', 'สร้างโครงการแล้ว ขั้นต่อไป: นำเข้าครุภัณฑ์ และมอบหมายกรรมการ');
    redirect('inspection_project.php', ['id' => $id]);
}

// งานตรวจของฉัน
$mine = $pdo->prepare("SELECT p.id, p.name, p.fiscal_year, p.end_date,
        COUNT(ii.id) AS total, SUM(CASE WHEN ii.status <> 'pending' THEN 1 ELSE 0 END) AS done
    FROM inspection_items ii JOIN inspection_projects p ON p.id = ii.project_id
    LEFT JOIN inspection_group_members gm ON gm.group_id = ii.group_id AND gm.user_id = ?
    WHERE p.status = 'in_progress' AND (ii.assigned_to = ? OR gm.user_id IS NOT NULL)
    GROUP BY p.id, p.name, p.fiscal_year, p.end_date ORDER BY p.fiscal_year DESC");
$mine->execute([uid(), uid()]);
$mine = $mine->fetchAll();

$projects = [];
$orders = [];
if ($officer) {
    $projects = $pdo->query("SELECT p.*, MAX(o.order_number) AS order_number, COUNT(ii.id) AS total, SUM(CASE WHEN ii.status <> 'pending' THEN 1 ELSE 0 END) AS done,
            SUM(CASE WHEN ii.status IN ('damaged','deteriorated') THEN 1 ELSE 0 END) AS bad, SUM(CASE WHEN ii.status = 'not_found' THEN 1 ELSE 0 END) AS lost
        FROM inspection_projects p LEFT JOIN committee_orders o ON o.id = p.committee_order_id
        LEFT JOIN inspection_items ii ON ii.project_id = p.id
        GROUP BY p.id ORDER BY p.fiscal_year DESC, p.id DESC")->fetchAll();
    $orders = $pdo->query("SELECT id, CONCAT('ปีงบ ', fiscal_year, CASE WHEN order_number IS NULL THEN '' ELSE CONCAT(' — คำสั่งที่ ', order_number) END) FROM committee_orders WHERE status = 'active' ORDER BY fiscal_year DESC")->fetchAll(PDO::FETCH_KEY_PAIR);
}

page_header('ตรวจสอบครุภัณฑ์ประจำปี', 'inspection');
?>
<div class="card">
    <?= card_head('งานตรวจสอบของฉัน') ?>
    <?php if (!$mine): ?>
        <div class="empty"><?= icon('clipboard') ?><p>ยังไม่มีงานตรวจสอบที่มอบหมายให้คุณ</p></div>
    <?php else: ?>
        <div class="grid-3">
        <?php foreach ($mine as $m): $pct = $m['total'] ? round($m['done'] / $m['total'] * 100) : 0; ?>
            <a class="stat" href="<?= e(url('inspection_check.php', ['project' => $m['id']])) ?>">
                <small>ปีงบ <?= e($m['fiscal_year']) ?><?= $m['end_date'] ? ' · ภายใน ' . e(thai_date($m['end_date'])) : '' ?></small>
                <b style="font-size:17px"><?= e($m['name']) ?></b>
                <div class="progress" style="margin:8px 0 4px"><span style="width:<?= $pct ?>%"></span></div>
                <small>ตรวจแล้ว <?= (int) $m['done'] ?> / <?= (int) $m['total'] ?> รายการ (<?= $pct ?>%)</small>
            </a>
        <?php endforeach; ?>
        </div>
    <?php endif; ?>
</div>

<?php if ($officer): ?>
    <?php if (get('new')): ?>
    <form class="card" method="post">
        <?= card_head('สร้างโครงการตรวจสอบ') ?>
        <?= csrf_field() ?><input type="hidden" name="action" value="create">
        <div class="form-grid">
            <label class="full">ชื่อโครงการ <span class="req">*</span><input name="name" required maxlength="255" value="ตรวจสอบพัสดุประจำปีงบประมาณ <?= current_fiscal_year() ?>"></label>
            <label>ปีงบประมาณ (พ.ศ.) <span class="req">*</span><input type="number" name="fiscal_year" min="2500" max="2700" value="<?= current_fiscal_year() ?>" required></label>
            <label>คำสั่งแต่งตั้งกรรมการ<select name="committee_order_id"><?= options($orders, null, '— ไม่ระบุ —') ?></select></label>
            <label>วันเริ่มต้น<input type="date" name="start_date"></label>
            <label>วันสิ้นสุด<input type="date" name="end_date"></label>
        </div>
        <div class="form-actions">
            <button class="btn btn-primary" type="submit"><?= icon('check') ?> สร้างโครงการ</button>
            <a class="btn" href="<?= e(url('inspection.php')) ?>">ยกเลิก</a>
        </div>
    </form>
    <?php endif; ?>

    <div class="card">
        <?= card_head('โครงการตรวจสอบทั้งหมด', get('new') ? '' : '<a class="btn btn-primary btn-sm" href="' . e(url('inspection.php', ['new' => 1])) . '">' . icon('plus') . ' สร้างโครงการ</a>') ?>
        <div class="table-wrap"><table>
            <thead><tr><th>ปีงบ</th><th>โครงการ</th><th>ความคืบหน้า</th><th class="num">ชำรุด/เสื่อม</th><th class="num">ไม่พบ</th><th>สถานะ</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($projects as $p): $pct = $p['total'] ? round($p['done'] / $p['total'] * 100) : 0; ?>
                <tr>
                    <td class="code"><?= e($p['fiscal_year']) ?></td>
                    <td><a href="<?= e(url('inspection_project.php', ['id' => $p['id']])) ?>"><?= e($p['name']) ?></a><span class="sub"><?= $p['order_number'] ? 'คำสั่งที่ ' . e($p['order_number']) : '' ?></span></td>
                    <td style="min-width:160px"><div class="progress"><span style="width:<?= $pct ?>%"></span></div><span class="sub"><?= (int) $p['done'] ?> / <?= (int) $p['total'] ?> (<?= $pct ?>%)</span></td>
                    <td class="num"><?= (int) $p['bad'] ?></td>
                    <td class="num"><?= (int) $p['lost'] ?></td>
                    <td><?= status_badge(inspection_project_statuses(), $p['status']) ?></td>
                    <td class="actions"><a class="btn btn-sm" href="<?= e(url('inspection_project.php', ['id' => $p['id']])) ?>"><?= icon('settings') ?> จัดการ</a></td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$projects): ?><tr><td colspan="7" class="empty">ยังไม่มีโครงการ</td></tr><?php endif; ?>
            </tbody>
        </table></div>
    </div>
<?php endif; ?>
<?php page_footer();
