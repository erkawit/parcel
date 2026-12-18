<?php
require __DIR__ . '/inc/bootstrap.php';
require_role('admin', 'supply_officer');
$pdo = db();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $a = post('action');
    $tab = post('tab') ?: 'categories';

    if ($a === 'cat_save') {
        $name = mb_substr(post('name'), 0, 100);
        $id = int_or_null(post('id'));
        if ($name === '') { flash('error', 'กรุณากรอกชื่อหมวดหมู่'); redirect('master.php'); }
        $c = $pdo->prepare('SELECT COUNT(*) FROM asset_categories WHERE name = ? AND id <> ?');
        $c->execute([$name, (int) $id]);
        if ($c->fetchColumn()) { flash('error', 'มีหมวดหมู่นี้อยู่แล้ว'); redirect('master.php'); }
        if ($id) {
            $pdo->prepare('UPDATE asset_categories SET name = ?, description = ? WHERE id = ?')->execute([$name, mb_substr(post('description'), 0, 1000) ?: null, $id]);
        } else {
            $pdo->prepare('INSERT INTO asset_categories (name, description) VALUES (?, ?)')->execute([$name, mb_substr(post('description'), 0, 1000) ?: null]);
        }
        log_activity(uid(), 'category_save', "บันทึกหมวดหมู่ $name");
        flash('success', 'บันทึกหมวดหมู่แล้ว');
        redirect('master.php');
    }
    if ($a === 'cat_delete') {
        $id = (int) post('id');
        $c = $pdo->prepare('SELECT COUNT(*) FROM assets WHERE category_id = ?');
        $c->execute([$id]);
        if ($c->fetchColumn()) {
            flash('error', 'ลบไม่ได้ เพราะยังมีครุภัณฑ์อยู่ในหมวดหมู่นี้');
        } else {
            $pdo->prepare('DELETE FROM asset_categories WHERE id = ?')->execute([$id]);
            flash('success', 'ลบหมวดหมู่แล้ว');
        }
        redirect('master.php');
    }
    if ($a === 'loc_rename') {
        $old = post('old_name');
        $new = mb_substr(post('new_name'), 0, 255);
        if ($old === '' || $new === '') { flash('error', 'ข้อมูลไม่ครบ'); redirect('master.php', ['tab' => 'locations']); }
        $q = $pdo->prepare('UPDATE assets SET location = ? WHERE location = ?');
        $q->execute([$new, $old]);
        log_activity(uid(), 'location_rename', "เปลี่ยนชื่อที่ตั้ง \"$old\" เป็น \"$new\"");
        flash('success', "ปรับชื่อที่ตั้งแล้ว {$q->rowCount()} รายการ");
        redirect('master.php', ['tab' => 'locations']);
    }
    if ($a === 'unit_add') {
        $name = mb_substr(post('name'), 0, 100);
        if ($name !== '') {
            $pdo->prepare('INSERT INTO type_volume (type_volume) VALUES (?)')->execute([$name]);
            flash('success', 'เพิ่มหน่วยนับแล้ว');
        }
        redirect('master.php', ['tab' => 'units']);
    }
    if ($a === 'unit_delete') {
        $pdo->prepare('DELETE FROM type_volume WHERE id = ?')->execute([(int) post('id')]);
        flash('success', 'ลบหน่วยนับแล้ว');
        redirect('master.php', ['tab' => 'units']);
    }
}

$tab = in_array(get('tab'), ['categories', 'locations', 'units'], true) ? get('tab') : 'categories';
page_header('หมวดหมู่ / ที่ตั้ง / หน่วยนับ', 'master');
?>
<div class="tabs">
    <a class="<?= $tab === 'categories' ? 'active' : '' ?>" href="?tab=categories"><?= icon('tag') ?> หมวดหมู่ครุภัณฑ์</a>
    <a class="<?= $tab === 'locations' ? 'active' : '' ?>" href="?tab=locations"><?= icon('pin') ?> ที่ตั้ง</a>
    <a class="<?= $tab === 'units' ? 'active' : '' ?>" href="?tab=units"><?= icon('list') ?> หน่วยนับ</a>
</div>

<?php if ($tab === 'categories'):
    $rows = $pdo->query('SELECT c.*, COUNT(a.id) n FROM asset_categories c LEFT JOIN assets a ON a.category_id = c.id GROUP BY c.id ORDER BY c.name')->fetchAll(); ?>
<div class="card">
    <?= card_head('หมวดหมู่ครุภัณฑ์', '<button class="btn btn-primary btn-sm" type="button" data-open="dlg-cat" data-title="เพิ่มหมวดหมู่" data-fill=\'{"id":"","name":"","description":""}\'>' . icon('plus') . ' เพิ่มหมวดหมู่</button>') ?>
    <div class="table-wrap"><table>
        <thead><tr><th>ชื่อหมวดหมู่</th><th class="hide-sm">รายละเอียด</th><th class="num">จำนวนครุภัณฑ์</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($rows as $r): ?>
            <tr><td><b><?= e($r['name']) ?></b></td><td class="hide-sm"><?= e($r['description']) ?></td>
                <td class="num"><a href="<?= e(url('assets.php', ['category' => $r['id']])) ?>"><?= number_format($r['n']) ?></a></td>
                <td class="actions">
                    <button class="btn btn-sm" type="button" data-open="dlg-cat" data-title="แก้ไขหมวดหมู่" data-fill='<?= e(json_encode(['id' => (int) $r['id'], 'name' => $r['name'], 'description' => $r['description']], JSON_UNESCAPED_UNICODE)) ?>'><?= icon('edit') ?></button>
                    <?php if (!$r['n']): ?>
                    <form method="post" data-confirm="ลบหมวดหมู่ <?= e($r['name']) ?>?" data-danger><?= csrf_field() ?><input type="hidden" name="action" value="cat_delete"><input type="hidden" name="id" value="<?= (int) $r['id'] ?>">
                        <button class="btn btn-sm btn-danger" type="submit"><?= icon('trash') ?></button></form>
                    <?php endif; ?>
                </td></tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
</div>
<dialog class="modal" id="dlg-cat">
    <form method="post">
        <div class="modal-head"><h3>หมวดหมู่</h3><button class="modal-x" type="button" data-close>×</button></div>
        <div class="modal-body"><?= csrf_field() ?><input type="hidden" name="action" value="cat_save"><input type="hidden" name="id">
            <label>ชื่อหมวดหมู่ <span class="req">*</span><input name="name" required maxlength="100"></label>
            <label style="margin-top:10px">รายละเอียด<input name="description" maxlength="1000"></label></div>
        <div class="modal-foot"><button class="btn" type="button" data-close>ยกเลิก</button><button class="btn btn-primary" type="submit">บันทึก</button></div>
    </form>
</dialog>

<?php elseif ($tab === 'locations'):
    $rows = $pdo->query("SELECT location, COUNT(*) n FROM assets WHERE location IS NOT NULL AND location <> '' GROUP BY location ORDER BY location")->fetchAll(); ?>
<div class="card">
    <?= card_head('ที่ตั้งครุภัณฑ์') ?>
    <p class="hint" style="margin-top:-6px">ที่ตั้งเกิดจากการกรอกในข้อมูลครุภัณฑ์ — เปลี่ยนชื่อที่นี่จะปรับให้ครุภัณฑ์ทุกรายการในที่ตั้งนั้น (ใช้รวมชื่อที่สะกดต่างกันให้เป็นชื่อเดียวได้)</p>
    <div class="table-wrap"><table>
        <thead><tr><th>ที่ตั้ง</th><th class="num">จำนวนครุภัณฑ์</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($rows as $r): ?>
            <tr><td><?= e($r['location']) ?></td><td class="num"><a href="<?= e(url('assets.php', ['location' => $r['location']])) ?>"><?= number_format($r['n']) ?></a></td>
                <td class="actions"><button class="btn btn-sm" type="button" data-open="dlg-loc" data-fill='<?= e(json_encode(['old_name' => $r['location'], 'new_name' => $r['location']], JSON_UNESCAPED_UNICODE)) ?>'><?= icon('edit') ?> เปลี่ยนชื่อ</button></td></tr>
        <?php endforeach; ?>
        <?php if (!$rows): ?><tr><td colspan="3" class="empty">ยังไม่มีที่ตั้ง</td></tr><?php endif; ?>
        </tbody>
    </table></div>
</div>
<dialog class="modal" id="dlg-loc">
    <form method="post">
        <div class="modal-head"><h3>เปลี่ยนชื่อที่ตั้ง</h3><button class="modal-x" type="button" data-close>×</button></div>
        <div class="modal-body"><?= csrf_field() ?><input type="hidden" name="action" value="loc_rename"><input type="hidden" name="old_name">
            <label>ชื่อใหม่ <span class="req">*</span><input name="new_name" required maxlength="255"></label></div>
        <div class="modal-foot"><button class="btn" type="button" data-close>ยกเลิก</button><button class="btn btn-primary" type="submit">บันทึก</button></div>
    </form>
</dialog>

<?php else:
    $rows = [];
    try { $rows = $pdo->query('SELECT id, type_volume FROM type_volume ORDER BY type_volume')->fetchAll(); } catch (Throwable $e) { } ?>
<div class="grid-2">
    <div class="card">
        <?= card_head('หน่วยนับ (ใช้ในคำขอซื้อ)') ?>
        <div class="table-wrap"><table><tbody>
            <?php foreach ($rows as $r): ?>
                <tr><td><?= e($r['type_volume']) ?></td><td class="actions">
                    <form method="post" data-confirm="ลบหน่วยนับ <?= e($r['type_volume']) ?>?" data-danger><?= csrf_field() ?><input type="hidden" name="action" value="unit_delete"><input type="hidden" name="id" value="<?= (int) $r['id'] ?>">
                        <button class="btn btn-sm btn-danger" type="submit"><?= icon('trash') ?></button></form></td></tr>
            <?php endforeach; ?>
            <?php if (!$rows): ?><tr><td class="empty">ยังไม่มีหน่วยนับ</td></tr><?php endif; ?>
        </tbody></table></div>
    </div>
    <form class="card" method="post">
        <?= card_head('เพิ่มหน่วยนับ') ?>
        <?= csrf_field() ?><input type="hidden" name="action" value="unit_add">
        <label>ชื่อหน่วยนับ<input name="name" required maxlength="100" placeholder="เช่น เครื่อง, ชุด, กล่อง"></label>
        <div class="form-actions"><button class="btn btn-primary" type="submit"><?= icon('plus') ?> เพิ่ม</button></div>
    </form>
</div>
<?php endif; ?>
<?php page_footer();
