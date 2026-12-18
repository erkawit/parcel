<?php
require __DIR__ . '/inc/bootstrap.php';
require __DIR__ . '/inc/upload.php';
require_role('admin', 'supply_officer', 'director', 'department_head');
$pdo = db();
$canEdit = can_manage_assets();

// ---------- ลบครุภัณฑ์ ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && post('action') === 'delete') {
    if (!$canEdit) {
        flash('error', 'ไม่มีสิทธิ์ลบครุภัณฑ์');
        redirect('assets.php');
    }
    $id = (int) post('id');
    $st = $pdo->prepare('SELECT asset_code, name, image FROM assets WHERE id = ?');
    $st->execute([$id]);
    $a = $st->fetch();
    if ($a) {
        try {
            $pdo->prepare('DELETE FROM assets WHERE id = ?')->execute([$id]);
            delete_upload($a['image']);
            log_activity(uid(), 'asset_delete', "ลบครุภัณฑ์ {$a['asset_code']} {$a['name']}");
            flash('success', "ลบครุภัณฑ์ {$a['asset_code']} แล้ว");
        } catch (PDOException $e) {
            flash('error', 'ลบไม่ได้ เพราะครุภัณฑ์นี้มีประวัติการใช้งานอยู่ แนะนำให้เปลี่ยนสถานะเป็น "จำหน่ายแล้ว" แทน');
        }
    }
    redirect('assets.php', array_filter(['q' => post('q'), 'page' => post('page')]));
}

// ---------- ตัวกรอง ----------
$q = mb_substr(get('q'), 0, 100);
$cat = int_or_null(get('category'));
$status = get('status');
$loc = get('location');
$holder = get('holder');

list($where, $params) = asset_scope();
$where = [$where];
if ($q !== '') {
    $where[] = '(a.asset_code LIKE ? OR a.name LIKE ? OR a.serial_number LIKE ? OR a.brand LIKE ? OR a.model LIKE ?)';
    $like = "%$q%";
    array_push($params, $like, $like, $like, $like, $like);
}
if ($cat) { $where[] = 'a.category_id = ?'; $params[] = $cat; }
if ($status !== '' && isset(asset_statuses()[$status])) { $where[] = 'a.status = ?'; $params[] = $status; }
if ($loc !== '') { $where[] = 'a.location = ?'; $params[] = $loc; }
if ($holder === 'none') { $where[] = 'a.holder_id IS NULL'; }
elseif (int_or_null($holder)) { $where[] = 'a.holder_id = ?'; $params[] = (int) $holder; }
$whereSql = implode(' AND ', $where);

// ส่งออก CSV
if (get('export') === 'csv') {
    $st = $pdo->prepare("SELECT a.asset_code, a.name, c.name AS category, a.brand, a.model, a.serial_number, a.purchase_date, a.purchase_price,
        a.location, h.username AS holder_username, h.full_name AS holder_name, a.status, a.notes
        FROM assets a LEFT JOIN asset_categories c ON c.id = a.category_id LEFT JOIN users h ON h.id = a.holder_id
        WHERE $whereSql ORDER BY a.asset_code");
    $st->execute($params);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="assets_' . date('Ymd_His') . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['รหัสครุภัณฑ์', 'ชื่อครุภัณฑ์', 'หมวดหมู่', 'ยี่ห้อ', 'รุ่น', 'Serial', 'วันที่จัดซื้อ', 'ราคา', 'ที่ตั้ง', 'ชื่อผู้ใช้ผู้ถือครอง', 'ผู้ถือครอง', 'สถานะ', 'หมายเหตุ']);
    while ($r = $st->fetch()) {
        $r['status'] = asset_statuses()[$r['status']][0] ?? $r['status'];
        // กันสูตร Excel อันตราย
        foreach ($r as $k => $v) {
            if (is_string($v) && $v !== '' && strpos('=+-@', $v[0]) !== false && !is_numeric($v)) $r[$k] = "'" . $v;
        }
        fputcsv($out, array_values($r));
    }
    fclose($out);
    log_activity(uid(), 'asset_export', 'ส่งออกรายการครุภัณฑ์ (CSV)');
    exit;
}

$st = $pdo->prepare("SELECT COUNT(*) FROM assets a LEFT JOIN users h ON h.id = a.holder_id WHERE $whereSql");
$st->execute($params);
$total = (int) $st->fetchColumn();
list($offset, $limit, $page, $pages) = paginate($total, 25);

$st = $pdo->prepare("SELECT a.*, c.name AS category_name, h.full_name AS holder_name
    FROM assets a LEFT JOIN asset_categories c ON c.id = a.category_id LEFT JOIN users h ON h.id = a.holder_id
    WHERE $whereSql ORDER BY a.asset_code LIMIT $limit OFFSET $offset");
$st->execute($params);
$rows = $st->fetchAll();

$cats = $pdo->query('SELECT id, name FROM asset_categories ORDER BY name')->fetchAll(PDO::FETCH_KEY_PAIR);
$locs = $pdo->query("SELECT DISTINCT location FROM assets WHERE location IS NOT NULL AND location <> '' ORDER BY location")->fetchAll(PDO::FETCH_COLUMN);
$statusOpts = array_map(function ($s) { return $s[0]; }, asset_statuses());

page_header('ทะเบียนครุภัณฑ์', 'assets');
?>
<div class="page-actions">
    <?php if ($canEdit): ?>
        <a class="btn btn-primary" href="<?= e(url('asset_form.php')) ?>"><?= icon('plus') ?> เพิ่มครุภัณฑ์</a>
        <a class="btn" href="<?= e(url('asset_import.php')) ?>"><?= icon('upload') ?> นำเข้าจากไฟล์</a>
    <?php endif; ?>
    <a class="btn" href="?<?= e(http_build_query(array_merge($_GET, ['export' => 'csv', 'page' => null]))) ?>"><?= icon('download') ?> ส่งออก Excel (CSV)</a>
    <span class="spacer"></span>
</div>

<div class="card">
    <form class="toolbar" method="get">
        <label class="grow">ค้นหา
            <input type="search" name="q" value="<?= e($q) ?>" placeholder="รหัส, ชื่อ, Serial, ยี่ห้อ, รุ่น">
        </label>
        <label>หมวดหมู่
            <select name="category" data-autosubmit><?= options($cats, $cat, 'ทั้งหมด') ?></select>
        </label>
        <label>สถานะ
            <select name="status" data-autosubmit><?= options($statusOpts, $status, 'ทั้งหมด') ?></select>
        </label>
        <label>ที่ตั้ง
            <select name="location" data-autosubmit><?= options(array_combine($locs, $locs) ?: [], $loc, 'ทั้งหมด') ?></select>
        </label>
        <button class="btn btn-primary" type="submit"><?= icon('search') ?> ค้นหา</button>
        <?php if ($q !== '' || $cat || $status !== '' || $loc !== '' || $holder !== ''): ?>
            <a class="btn" href="<?= e(url('assets.php')) ?>">ล้างตัวกรอง</a>
        <?php endif; ?>
    </form>

    <div class="table-wrap">
        <table>
            <thead><tr>
                <th></th><th>รหัสครุภัณฑ์</th><th>ชื่อครุภัณฑ์</th><th class="hide-sm">หมวดหมู่</th><th class="hide-sm">ผู้ถือครอง</th>
                <th class="hide-sm">ที่ตั้ง</th><th class="num">ราคา (บาท)</th><th>สถานะ</th><th></th>
            </tr></thead>
            <tbody>
            <?php foreach ($rows as $r): ?>
                <tr>
                    <td><?php if ($r['image']): ?><img class="thumb" src="<?= e(file_url($r['image'])) ?>" alt="" loading="lazy"><?php else: ?><span class="thumb"></span><?php endif; ?></td>
                    <td class="code"><a href="<?= e(url('asset_view.php', ['id' => $r['id']])) ?>"><?= e($r['asset_code']) ?></a></td>
                    <td><?= e($r['name']) ?><?php if ($r['brand'] || $r['model']): ?><span class="sub"><?= e(trim($r['brand'] . ' ' . $r['model'])) ?></span><?php endif; ?></td>
                    <td class="hide-sm"><?= e($r['category_name'] ?: '-') ?></td>
                    <td class="hide-sm"><?= e($r['holder_name'] ?: '-') ?></td>
                    <td class="hide-sm"><?= e($r['location'] ?: '-') ?></td>
                    <td class="num"><?= money($r['purchase_price']) ?></td>
                    <td><?= status_badge(asset_statuses(), $r['status']) ?></td>
                    <td class="actions">
                        <a class="btn btn-sm" href="<?= e(url('asset_view.php', ['id' => $r['id']])) ?>" title="ดูรายละเอียด"><?= icon('eye') ?></a>
                        <?php if ($canEdit): ?>
                            <a class="btn btn-sm" href="<?= e(url('asset_form.php', ['id' => $r['id']])) ?>" title="แก้ไข"><?= icon('edit') ?></a>
                            <form method="post" data-confirm="ลบครุภัณฑ์ <?= e($r['asset_code']) ?> ใช่หรือไม่? (ลบแล้วกู้คืนไม่ได้)" data-confirm-ok="ลบ" data-danger>
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="delete">
                                <input type="hidden" name="id" value="<?= (int) $r['id'] ?>">
                                <input type="hidden" name="q" value="<?= e($q) ?>">
                                <input type="hidden" name="page" value="<?= (int) $page ?>">
                                <button class="btn btn-sm btn-danger" type="submit" title="ลบ"><?= icon('trash') ?></button>
                            </form>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$rows): ?><tr><td colspan="9" class="empty">ไม่พบครุภัณฑ์ตามเงื่อนไข</td></tr><?php endif; ?>
            </tbody>
        </table>
    </div>
    <?= pager_html($page, $pages, $total) ?>
</div>
<?php page_footer();
