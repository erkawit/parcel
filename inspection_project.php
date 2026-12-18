<?php
require __DIR__ . '/inc/bootstrap.php';
require_role('admin', 'supply_officer');
$pdo = db();

$id = (int) get('id', post('id'));
$st = $pdo->prepare('SELECT p.*, o.order_number, o.fiscal_year AS order_year FROM inspection_projects p LEFT JOIN committee_orders o ON o.id = p.committee_order_id WHERE p.id = ?');
$st->execute([$id]);
$project = $st->fetch();
if (!$project) {
    flash('error', 'ไม่พบโครงการ');
    redirect('inspection.php');
}
$back = function ($extra = []) use ($id) { redirect('inspection_project.php', array_merge(['id' => $id], $extra)); };

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = post('action');

    if ($action === 'status') {
        $s = post('status');
        if (isset(inspection_project_statuses()[$s])) {
            $pdo->prepare('UPDATE inspection_projects SET status = ? WHERE id = ?')->execute([$s, $id]);
            log_activity(uid(), 'inspection_status', "โครงการ {$project['name']}: " . inspection_project_statuses()[$s][0]);
            if ($s === 'in_progress') {
                $who = $pdo->prepare('SELECT DISTINCT x.uid FROM (SELECT assigned_to AS uid FROM inspection_items WHERE project_id = ? AND assigned_to IS NOT NULL
                    UNION SELECT gm.user_id FROM inspection_group_members gm JOIN inspection_groups g ON g.id = gm.group_id WHERE g.project_id = ?) x');
                $who->execute([$id, $id]);
                foreach ($who->fetchAll(PDO::FETCH_COLUMN) as $u) {
                    notify($u, 'เริ่มการตรวจสอบครุภัณฑ์ประจำปี', $project['name'], 'inspection_check.php?project=' . $id);
                    telegram_notify_user($u, 'committee', "<b>📋 เริ่มการตรวจสอบครุภัณฑ์ประจำปี</b>\n" . tg($project['name']) . "\nเข้าเมนู ตรวจสอบประจำปี เพื่อบันทึกผล");
                }
            }
            flash('success', 'เปลี่ยนสถานะโครงการแล้ว');
        }
        $back();
    }

    if ($action === 'import') {
        $mode = post('mode');
        $where = "a.status NOT IN ('retired','transferred')";
        $params = [];
        if ($mode === 'category' && int_or_null(post('category_id'))) { $where .= ' AND a.category_id = ?'; $params[] = (int) post('category_id'); }
        if ($mode === 'location' && post('location') !== '') { $where .= ' AND a.location = ?'; $params[] = post('location'); }
        $sql = "INSERT INTO inspection_items (project_id, asset_id)
            SELECT " . (int) $id . ", a.id FROM assets a WHERE $where AND NOT EXISTS (SELECT 1 FROM inspection_items x WHERE x.project_id = " . (int) $id . " AND x.asset_id = a.id)";
        $q = $pdo->prepare($sql);
        $q->execute($params);
        $n = $q->rowCount();
        log_activity(uid(), 'inspection_import', "นำเข้า $n รายการ เข้าโครงการ {$project['name']}");
        flash('success', "นำเข้าครุภัณฑ์ $n รายการ");
        $back();
    }

    if ($action === 'clear_pending') {
        $q = $pdo->prepare("DELETE FROM inspection_items WHERE project_id = ? AND status = 'pending'");
        $q->execute([$id]);
        flash('success', 'นำรายการที่ยังไม่ตรวจออก ' . $q->rowCount() . ' รายการ');
        $back();
    }

    if ($action === 'save_group') {
        $gid = int_or_null(post('group_id'));
        $name = mb_substr(post('name'), 0, 255);
        $members = array_unique(array_filter(array_map('intval', (array) ($_POST['member_user'] ?? []))));
        $locations = array_values(array_filter(array_map('trim', (array) ($_POST['locations'] ?? []))));
        if ($name === '') { flash('error', 'กรุณาตั้งชื่อกลุ่ม'); $back(['group' => $gid ?: 'new']); }
        $pdo->beginTransaction();
        if ($gid) {
            $pdo->prepare('UPDATE inspection_groups SET name = ?, description = ? WHERE id = ? AND project_id = ?')->execute([$name, mb_substr(post('description'), 0, 1000) ?: null, $gid, $id]);
            $pdo->prepare('DELETE FROM inspection_group_members WHERE group_id = ?')->execute([$gid]);
        } else {
            $pdo->prepare('INSERT INTO inspection_groups (project_id, name, description) VALUES (?, ?, ?)')->execute([$id, $name, mb_substr(post('description'), 0, 1000) ?: null]);
            $gid = (int) $pdo->lastInsertId();
        }
        $ins = $pdo->prepare('INSERT INTO inspection_group_members (group_id, user_id) VALUES (?, ?)');
        foreach ($members as $m) $ins->execute([$gid, $m]);
        $count = 0;
        if ($locations) {
            $ph = implode(',', array_fill(0, count($locations), '?'));
            $q = $pdo->prepare("UPDATE inspection_items SET group_id = ? WHERE project_id = ? AND asset_id IN (SELECT a.id FROM assets a WHERE TRIM(COALESCE(a.location,'')) IN ($ph))");
            $q->execute(array_merge([$gid, $id], $locations));
            $count = $q->rowCount();
        }
        $pdo->commit();
        flash('success', "บันทึกกลุ่ม \"$name\" แล้ว" . ($count ? " และมอบหมายครุภัณฑ์ $count รายการ" : ''));
        $back();
    }

    if ($action === 'delete_group') {
        $gid = (int) post('group_id');
        $pdo->prepare('UPDATE inspection_items SET group_id = NULL WHERE group_id = ? AND project_id = ?')->execute([$gid, $id]);
        $pdo->prepare('DELETE FROM inspection_group_members WHERE group_id = ?')->execute([$gid]);
        $pdo->prepare('DELETE FROM inspection_groups WHERE id = ? AND project_id = ?')->execute([$gid, $id]);
        flash('success', 'ลบกลุ่มแล้ว');
        $back();
    }

    if ($action === 'assign_user') {
        $u = (int) post('user_id');
        $where = 'project_id = ?';
        if (post('mode') === 'unassigned') $where .= ' AND assigned_to IS NULL AND group_id IS NULL';
        $q = $pdo->prepare("UPDATE inspection_items SET assigned_to = ? WHERE $where");
        $q->execute([$u, $id]);
        notify($u, 'มอบหมายการตรวจสอบครุภัณฑ์', "คุณได้รับมอบหมายให้ตรวจสอบ {$q->rowCount()} รายการ ({$project['name']})", 'inspection_check.php?project=' . $id);
        flash('success', 'มอบหมาย ' . $q->rowCount() . ' รายการแล้ว');
        $back();
    }
}

// ---------- ข้อมูล ----------
$stats = $pdo->prepare('SELECT status, COUNT(*) n FROM inspection_items WHERE project_id = ? GROUP BY status');
$stats->execute([$id]);
$stats = $stats->fetchAll(PDO::FETCH_KEY_PAIR);
$total = array_sum($stats);
$done = $total - (int) ($stats['pending'] ?? 0);

$groups = $pdo->prepare("SELECT g.*, (SELECT COUNT(*) FROM inspection_items i WHERE i.group_id = g.id) AS items,
        (SELECT COUNT(*) FROM inspection_items i WHERE i.group_id = g.id AND i.status <> 'pending') AS done,
        (SELECT " . sql_group_concat('u.full_name') . " FROM inspection_group_members gm JOIN users u ON u.id = gm.user_id WHERE gm.group_id = g.id) AS members
    FROM inspection_groups g WHERE g.project_id = ? ORDER BY g.name");
$groups->execute([$id]);
$groups = $groups->fetchAll();

$users = $pdo->query('SELECT id, full_name FROM users WHERE status = 1 ORDER BY full_name')->fetchAll(PDO::FETCH_KEY_PAIR);
$cats = $pdo->query('SELECT id, name FROM asset_categories ORDER BY name')->fetchAll(PDO::FETCH_KEY_PAIR);
$allLocs = $pdo->query("SELECT DISTINCT location FROM assets WHERE location IS NOT NULL AND location <> '' ORDER BY location")->fetchAll(PDO::FETCH_COLUMN);
$projLocs = $pdo->prepare("SELECT TRIM(COALESCE(a.location,'')) loc, COUNT(*) n, MAX(g.name) grp FROM inspection_items ii JOIN assets a ON a.id = ii.asset_id
    LEFT JOIN inspection_groups g ON g.id = ii.group_id WHERE ii.project_id = ? GROUP BY loc ORDER BY loc");
$projLocs->execute([$id]);
$projLocs = $projLocs->fetchAll();

// กลุ่มที่กำลังแก้ไข
$editGroup = null;
if (get('group')) {
    if (get('group') === 'new') {
        $editGroup = ['id' => null, 'name' => '', 'description' => '', 'members' => [null]];
    } else {
        $g = $pdo->prepare('SELECT * FROM inspection_groups WHERE id = ? AND project_id = ?');
        $g->execute([(int) get('group'), $id]);
        if ($editGroup = $g->fetch()) {
            $m = $pdo->prepare('SELECT user_id FROM inspection_group_members WHERE group_id = ?');
            $m->execute([$editGroup['id']]);
            $editGroup['members'] = $m->fetchAll(PDO::FETCH_COLUMN) ?: [null];
        }
    }
}

// รายการครุภัณฑ์
$fStatus = get('status');
$fGroup = get('group_f');
$w = ['ii.project_id = ?'];
$p = [$id];
if (isset(inspection_item_statuses()[$fStatus])) { $w[] = 'ii.status = ?'; $p[] = $fStatus; }
if ($fGroup === 'none') $w[] = 'ii.group_id IS NULL';
elseif (int_or_null($fGroup)) { $w[] = 'ii.group_id = ?'; $p[] = (int) $fGroup; }
$ws = implode(' AND ', $w);

if (get('export') === 'csv') {
    $q = $pdo->prepare("SELECT a.asset_code, a.name, a.location, g.name AS grp, ii.status, ii.note, u.full_name, ii.inspected_at FROM inspection_items ii
        JOIN assets a ON a.id = ii.asset_id LEFT JOIN inspection_groups g ON g.id = ii.group_id LEFT JOIN users u ON u.id = ii.inspected_by WHERE $ws ORDER BY a.asset_code");
    $q->execute($p);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="inspection_' . $id . '.csv"');
    $o = fopen('php://output', 'w');
    fwrite($o, "\xEF\xBB\xBF");
    fputcsv($o, ['รหัสครุภัณฑ์', 'ชื่อ', 'ที่ตั้ง', 'กลุ่ม', 'ผลการตรวจ', 'หมายเหตุ', 'ผู้ตรวจ', 'วันที่ตรวจ']);
    while ($r = $q->fetch()) {
        $r['status'] = inspection_item_statuses()[$r['status']][0] ?? $r['status'];
        fputcsv($o, array_values($r));
    }
    fclose($o);
    exit;
}

$q = $pdo->prepare("SELECT COUNT(*) FROM inspection_items ii WHERE $ws");
$q->execute($p);
$itemTotal = (int) $q->fetchColumn();
list($offset, $limit, $page, $pages) = paginate($itemTotal, 30);
$q = $pdo->prepare("SELECT ii.*, a.asset_code, a.name, a.location, g.name AS grp, au.full_name AS assignee, u.full_name AS inspector FROM inspection_items ii
    JOIN assets a ON a.id = ii.asset_id LEFT JOIN inspection_groups g ON g.id = ii.group_id LEFT JOIN users au ON au.id = ii.assigned_to
    LEFT JOIN users u ON u.id = ii.inspected_by WHERE $ws ORDER BY a.asset_code LIMIT $limit OFFSET $offset");
$q->execute($p);
$items = $q->fetchAll();

$reports = [];
try {
    $r = $pdo->prepare('SELECT r.*, u.full_name FROM inspection_reports r LEFT JOIN users u ON u.id = r.user_id WHERE r.project_id = ? ORDER BY r.created_at DESC');
    $r->execute([$id]);
    $reports = $r->fetchAll();
} catch (Throwable $e) { /* ignore */ }

page_header($project['name'], 'inspection', 'โครงการตรวจสอบประจำปี ' . $project['fiscal_year']);
$statusForm = function ($status, $label, $cls = 'btn') use ($id) {
    return '<form method="post" class="inline" data-confirm="' . e('เปลี่ยนสถานะเป็น "' . $label . '"?') . '">' . csrf_field()
        . '<input type="hidden" name="action" value="status"><input type="hidden" name="id" value="' . $id . '"><input type="hidden" name="status" value="' . $status . '">'
        . '<button class="' . $cls . '" type="submit">' . e($label) . '</button></form>';
};
?>
<div class="page-actions">
    <a class="btn" href="<?= e(url('inspection.php')) ?>">‹ กลับ</a>
    <?= status_badge(inspection_project_statuses(), $project['status']) ?>
    <span class="spacer"></span>
    <?php if ($project['status'] === 'draft'): ?><?= $statusForm('in_progress', 'เริ่มการตรวจสอบ', 'btn btn-primary') ?><?php endif; ?>
    <?php if ($project['status'] === 'in_progress'): ?><?= $statusForm('completed', 'ปิดโครงการ (เสร็จสิ้น)', 'btn btn-ok') ?><?= $statusForm('draft', 'กลับเป็นร่าง') ?><?php endif; ?>
    <?php if (in_array($project['status'], ['completed', 'cancelled'], true)): ?><?= $statusForm('in_progress', 'เปิดการตรวจสอบอีกครั้ง') ?><?php endif; ?>
    <?php if ($project['status'] !== 'cancelled'): ?><?= $statusForm('cancelled', 'ยกเลิกโครงการ', 'btn btn-danger') ?><?php endif; ?>
    <a class="btn" href="<?= e(url('inspection_check.php', ['project' => $id])) ?>"><?= icon('clipboard') ?> หน้าบันทึกผล</a>
</div>

<div class="grid-4">
    <div class="stat"><small>ครุภัณฑ์ในโครงการ</small><b><?= number_format($total) ?></b></div>
    <div class="stat ok"><small>ตรวจแล้ว</small><b><?= number_format($done) ?> <span style="font-size:15px">(<?= $total ? round($done / $total * 100) : 0 ?>%)</span></b></div>
    <div class="stat gold"><small>ชำรุด / เสื่อมสภาพ</small><b><?= number_format(($stats['damaged'] ?? 0) + ($stats['deteriorated'] ?? 0)) ?></b></div>
    <div class="stat bad"><small>ไม่พบ</small><b><?= number_format($stats['not_found'] ?? 0) ?></b></div>
</div>

<div class="grid-2" style="margin-top:16px">
    <form class="card" method="post">
        <?= card_head('1. นำเข้าครุภัณฑ์เข้าโครงการ') ?>
        <?= csrf_field() ?><input type="hidden" name="action" value="import"><input type="hidden" name="id" value="<?= $id ?>">
        <div class="form-grid">
            <label class="full check"><input type="radio" name="mode" value="all" checked> ครุภัณฑ์ทั้งหมดที่ยังใช้งาน (ไม่รวมจำหน่าย/โอนออก)</label>
            <label class="check"><input type="radio" name="mode" value="category"> เฉพาะหมวดหมู่</label>
            <select name="category_id"><?= options($cats, null, '— เลือกหมวดหมู่ —') ?></select>
            <label class="check"><input type="radio" name="mode" value="location"> เฉพาะที่ตั้ง</label>
            <select name="location"><?= options(array_combine($allLocs, $allLocs) ?: [], null, '— เลือกที่ตั้ง —') ?></select>
        </div>
        <p class="hint">รายการที่อยู่ในโครงการแล้วจะไม่ถูกนำเข้าซ้ำ</p>
        <div class="form-actions">
            <button class="btn btn-primary" type="submit"><?= icon('download') ?> นำเข้า</button>
            <?php if ($total): ?>
            <button class="btn btn-danger" type="submit" name="action" value="clear_pending" data-confirm="นำรายการที่ยังไม่ได้ตรวจออกจากโครงการทั้งหมด?">นำรายการที่ยังไม่ตรวจออก</button>
            <?php endif; ?>
        </div>
    </form>

    <form class="card" method="post">
        <?= card_head('มอบหมายให้กรรมการรายบุคคล (ทางเลือก)') ?>
        <?= csrf_field() ?><input type="hidden" name="action" value="assign_user"><input type="hidden" name="id" value="<?= $id ?>">
        <div class="form-grid">
            <label class="full">กรรมการ<select name="user_id" required><?= options($users, null, '— เลือก —') ?></select></label>
            <label class="full check"><input type="radio" name="mode" value="unassigned" checked> เฉพาะรายการที่ยังไม่มีผู้รับผิดชอบ/กลุ่ม</label>
            <label class="full check"><input type="radio" name="mode" value="all"> ทุกรายการในโครงการ</label>
        </div>
        <p class="hint">แนะนำให้ใช้ "กลุ่มกรรมการ" ด้านล่าง แบ่งงานตามที่ตั้งจะสะดวกกว่า</p>
        <div class="form-actions"><button class="btn btn-primary" type="submit"><?= icon('user') ?> มอบหมาย</button></div>
    </form>
</div>

<div class="card">
    <?= card_head('2. กลุ่มกรรมการและพื้นที่รับผิดชอบ', $editGroup ? '' : '<a class="btn btn-primary btn-sm" href="' . e(url('inspection_project.php', ['id' => $id, 'group' => 'new'])) . '">' . icon('plus') . ' สร้างกลุ่ม</a>') ?>
    <?php if ($editGroup): ?>
    <form method="post" style="margin-bottom:18px">
        <?= csrf_field() ?><input type="hidden" name="action" value="save_group"><input type="hidden" name="id" value="<?= $id ?>">
        <?php if ($editGroup['id']): ?><input type="hidden" name="group_id" value="<?= (int) $editGroup['id'] ?>"><?php endif; ?>
        <div class="grid-2">
            <div>
                <div class="form-grid">
                    <label class="full">ชื่อกลุ่ม <span class="req">*</span><input name="name" value="<?= e($editGroup['name']) ?>" required maxlength="255" placeholder="เช่น กลุ่มอาคาร 1 ชั้น 2"></label>
                    <label class="full">รายละเอียด<input name="description" value="<?= e($editGroup['description']) ?>" maxlength="1000"></label>
                </div>
                <label style="margin-top:12px">กรรมการในกลุ่ม</label>
                <div id="grp-members">
                    <?php foreach ($editGroup['members'] as $m): ?>
                        <div class="row-item btn-row" style="margin-top:6px;flex-wrap:nowrap"><select name="member_user[]"><?= options($users, $m, '— เลือก —') ?></select><button class="btn btn-sm btn-danger" type="button" data-remove-row>×</button></div>
                    <?php endforeach; ?>
                </div>
                <template id="tpl-gm"><div class="row-item btn-row" style="margin-top:6px;flex-wrap:nowrap"><select name="member_user[]"><?= options($users, null, '— เลือก —') ?></select><button class="btn btn-sm btn-danger" type="button" data-remove-row>×</button></div></template>
                <button class="btn btn-sm" type="button" style="margin-top:8px" data-add-row="tpl-gm" data-target="grp-members"><?= icon('plus') ?> เพิ่มกรรมการ</button>
            </div>
            <div>
                <label>ที่ตั้งที่กลุ่มนี้รับผิดชอบ <span class="hint" style="display:inline">(ติ๊กเพื่อมอบหมายครุภัณฑ์ในที่ตั้งนั้นให้กลุ่มนี้)</span></label>
                <div class="table-wrap" style="max-height:320px;margin-top:6px"><table><tbody>
                    <?php foreach ($projLocs as $l): ?>
                        <tr><td style="width:36px"><input type="checkbox" name="locations[]" value="<?= e($l['loc']) ?>"></td>
                            <td><?= e($l['loc'] !== '' ? $l['loc'] : '(ไม่ระบุที่ตั้ง)') ?><?php if ($l['grp']): ?><span class="sub">ปัจจุบัน: <?= e($l['grp']) ?></span><?php endif; ?></td>
                            <td class="num"><?= (int) $l['n'] ?></td></tr>
                    <?php endforeach; ?>
                    <?php if (!$projLocs): ?><tr><td class="empty">นำเข้าครุภัณฑ์ก่อน</td></tr><?php endif; ?>
                </tbody></table></div>
            </div>
        </div>
        <div class="form-actions">
            <button class="btn btn-primary" type="submit"><?= icon('check') ?> บันทึกกลุ่ม</button>
            <a class="btn" href="<?= e(url('inspection_project.php', ['id' => $id])) ?>">ยกเลิก</a>
        </div>
    </form>
    <?php endif; ?>
    <div class="table-wrap"><table>
        <thead><tr><th>กลุ่ม</th><th>กรรมการ</th><th>ความคืบหน้า</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($groups as $g): $pct = $g['items'] ? round($g['done'] / $g['items'] * 100) : 0; ?>
            <tr>
                <td><b><?= e($g['name']) ?></b><span class="sub"><?= e($g['description']) ?></span></td>
                <td class="small"><?= e($g['members'] ?: '-') ?></td>
                <td style="min-width:150px"><div class="progress"><span style="width:<?= $pct ?>%"></span></div><span class="sub"><?= (int) $g['done'] ?> / <?= (int) $g['items'] ?></span></td>
                <td class="actions">
                    <a class="btn btn-sm" href="<?= e(url('inspection_project.php', ['id' => $id, 'group' => $g['id']])) ?>"><?= icon('edit') ?></a>
                    <form method="post" data-confirm="ลบกลุ่ม <?= e($g['name']) ?>? (ครุภัณฑ์ในกลุ่มจะกลับเป็นยังไม่มอบหมาย)" data-danger>
                        <?= csrf_field() ?><input type="hidden" name="action" value="delete_group"><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="group_id" value="<?= (int) $g['id'] ?>">
                        <button class="btn btn-sm btn-danger" type="submit"><?= icon('trash') ?></button>
                    </form>
                </td>
            </tr>
        <?php endforeach; ?>
        <?php if (!$groups): ?><tr><td colspan="4" class="empty">ยังไม่มีกลุ่ม</td></tr><?php endif; ?>
        </tbody>
    </table></div>
</div>

<div class="card">
    <?= card_head('3. รายการครุภัณฑ์และผลการตรวจ', '<a class="btn btn-sm" href="?' . e(http_build_query(array_merge($_GET, ['export' => 'csv']))) . '">' . icon('download') . ' ส่งออก CSV</a>') ?>
    <form class="toolbar" method="get">
        <input type="hidden" name="id" value="<?= $id ?>">
        <label>ผลการตรวจ<select name="status" data-autosubmit><?= options(array_map(function ($s) { return $s[0]; }, inspection_item_statuses()), $fStatus, 'ทั้งหมด') ?></select></label>
        <label>กลุ่ม<select name="group_f" data-autosubmit><?= options(['none' => '(ยังไม่มีกลุ่ม)'] + array_column($groups, 'name', 'id'), $fGroup, 'ทั้งหมด') ?></select></label>
    </form>
    <div class="table-wrap"><table>
        <thead><tr><th>รหัส</th><th>ชื่อครุภัณฑ์</th><th class="hide-sm">ที่ตั้ง</th><th class="hide-sm">ผู้รับผิดชอบ</th><th>ผล</th><th class="hide-sm">ผู้ตรวจ</th></tr></thead>
        <tbody>
        <?php foreach ($items as $it): ?>
            <tr>
                <td class="code"><?= e($it['asset_code']) ?></td>
                <td><?= e($it['name']) ?><?php if ($it['note']): ?><span class="sub"><?= e($it['note']) ?></span><?php endif; ?></td>
                <td class="hide-sm"><?= e($it['location'] ?: '-') ?></td>
                <td class="hide-sm"><?= e($it['grp'] ?: ($it['assignee'] ?: '-')) ?></td>
                <td><?= status_badge(inspection_item_statuses(), $it['status']) ?><?php if ($it['photo']): ?> <a href="<?= e(file_url($it['photo'])) ?>" target="_blank" rel="noopener" title="รูป"><?= icon('image') ?></a><?php endif; ?></td>
                <td class="hide-sm"><?= e($it['inspector'] ?: '') ?><span class="sub"><?= $it['inspected_at'] ? e(thai_date($it['inspected_at'])) : '' ?></span></td>
            </tr>
        <?php endforeach; ?>
        <?php if (!$items): ?><tr><td colspan="6" class="empty">ไม่มีรายการ</td></tr><?php endif; ?>
        </tbody>
    </table></div>
    <?= pager_html($page, $pages, $itemTotal) ?>
</div>

<?php if ($reports): ?>
<div class="card">
    <?= card_head('รายงานจากกรรมการ') ?>
    <div class="table-wrap"><table><tbody>
        <?php foreach ($reports as $r): ?>
            <tr><td><?= e(thai_date($r['created_at'], true)) ?></td><td><?= e($r['full_name']) ?></td><td><?= e($r['comment']) ?></td>
                <td class="actions"><a class="btn btn-sm" href="<?= e(file_url($r['file_path'])) ?>" target="_blank" rel="noopener"><?= icon('file') ?> เปิด</a></td></tr>
        <?php endforeach; ?>
    </tbody></table></div>
</div>
<?php endif; ?>
<?php page_footer();
