<?php
require __DIR__ . '/inc/bootstrap.php';
require __DIR__ . '/inc/upload.php';
require_role('admin', 'supply_officer', 'director');
$pdo = db();

$id = int_or_null(get('id', post('id')));
$asset = [
    'asset_code' => '', 'name' => '', 'description' => '', 'category_id' => null, 'serial_number' => '', 'brand' => '', 'model' => '',
    'purchase_date' => '', 'purchase_price' => '', 'warranty_expire' => '', 'location' => '', 'building' => '', 'floor' => '', 'room' => '',
    'holder_id' => null, 'status' => 'active', 'image' => null, 'notes' => '',
];
if ($id) {
    $st = $pdo->prepare('SELECT * FROM assets WHERE id = ?');
    $st->execute([$id]);
    $found = $st->fetch();
    if (!$found) {
        flash('error', 'ไม่พบครุภัณฑ์');
        redirect('assets.php');
    }
    $asset = $found;
}

$errors = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $fields = ['asset_code', 'name', 'description', 'serial_number', 'brand', 'model', 'location', 'building', 'floor', 'room', 'notes'];
    foreach ($fields as $f) {
        $asset[$f] = mb_substr(post($f), 0, $f === 'description' || $f === 'notes' ? 5000 : 255);
    }
    $asset['category_id'] = int_or_null(post('category_id'));
    $asset['holder_id'] = int_or_null(post('holder_id'));
    $asset['purchase_date'] = date_or_null(post('purchase_date'));
    $asset['warranty_expire'] = date_or_null(post('warranty_expire'));
    $asset['purchase_price'] = money_or_zero(post('purchase_price'));
    $asset['status'] = isset(asset_statuses()[post('status')]) ? post('status') : 'active';
    $asset['floor'] = mb_substr($asset['floor'], 0, 10);
    $asset['room'] = mb_substr($asset['room'], 0, 50);

    if ($asset['asset_code'] === '') $errors[] = 'กรุณากรอกรหัสครุภัณฑ์';
    if ($asset['name'] === '') $errors[] = 'กรุณากรอกชื่อครุภัณฑ์';
    if ($asset['asset_code'] !== '') {
        $st = $pdo->prepare('SELECT COUNT(*) FROM assets WHERE asset_code = ? AND id <> ?');
        $st->execute([$asset['asset_code'], (int) $id]);
        if ($st->fetchColumn()) $errors[] = 'รหัสครุภัณฑ์นี้มีอยู่ในระบบแล้ว';
    }

    $newImage = null;
    if (!$errors && upload_present('image')) {
        try {
            $newImage = save_image_upload($_FILES['image'], 'asset_images');
        } catch (UploadError $e) {
            $errors[] = 'รูปภาพ: ' . $e->getMessage();
        }
    }

    if (!$errors) {
        $oldImage = $asset['image'];
        if ($newImage) $asset['image'] = $newImage;
        if (post('remove_image') === '1' && !$newImage) $asset['image'] = null;

        $cols = ['asset_code', 'name', 'description', 'category_id', 'serial_number', 'brand', 'model', 'purchase_date', 'purchase_price',
            'warranty_expire', 'location', 'building', 'floor', 'room', 'holder_id', 'status', 'image', 'notes'];
        $vals = [];
        foreach ($cols as $c) {
            $v = $asset[$c];
            $vals[] = ($v === '' && !in_array($c, ['asset_code', 'name'], true)) ? null : $v;
        }
        if ($id) {
            $set = implode(', ', array_map(function ($c) { return "$c = ?"; }, $cols));
            $pdo->prepare("UPDATE assets SET $set WHERE id = ?")->execute(array_merge($vals, [$id]));
            log_activity(uid(), 'asset_update', "แก้ไขครุภัณฑ์ {$asset['asset_code']} {$asset['name']}");
            flash('success', 'บันทึกการแก้ไขเรียบร้อย');
        } else {
            $ph = implode(', ', array_fill(0, count($cols), '?'));
            $pdo->prepare('INSERT INTO assets (' . implode(', ', $cols) . ") VALUES ($ph)")->execute($vals);
            $id = (int) $pdo->lastInsertId();
            log_activity(uid(), 'asset_create', "เพิ่มครุภัณฑ์ {$asset['asset_code']} {$asset['name']}");
            flash('success', 'เพิ่มครุภัณฑ์เรียบร้อย');
        }
        if ($oldImage && $oldImage !== $asset['image']) delete_upload($oldImage);
        redirect('asset_view.php', ['id' => $id]);
    } elseif ($newImage) {
        delete_upload($newImage);
    }
}

$cats = $pdo->query('SELECT id, name FROM asset_categories ORDER BY name')->fetchAll(PDO::FETCH_KEY_PAIR);
$users = $pdo->query("SELECT id, CONCAT(full_name, CASE WHEN department IS NULL OR department = '' THEN '' ELSE CONCAT(' (', department, ')') END) FROM users WHERE status = 1 ORDER BY full_name")->fetchAll(PDO::FETCH_KEY_PAIR);
$locs = $pdo->query("SELECT DISTINCT location FROM assets WHERE location IS NOT NULL AND location <> '' ORDER BY location")->fetchAll(PDO::FETCH_COLUMN);
$statusOpts = array_map(function ($s) { return $s[0]; }, asset_statuses());

page_header($id ? 'แก้ไขครุภัณฑ์' : 'เพิ่มครุภัณฑ์', 'assets', 'ทะเบียนครุภัณฑ์');
?>
<?php if ($errors): ?>
    <div class="flash flash-error"><?= icon('alert') ?><span><?= implode('<br>', array_map('e', $errors)) ?></span></div>
<?php endif; ?>

<form method="post" enctype="multipart/form-data" class="card">
    <?= card_head($id ? 'แก้ไขข้อมูล: ' . $asset['asset_code'] : 'ข้อมูลครุภัณฑ์ใหม่') ?>
    <?= csrf_field() ?>
    <?php if ($id): ?><input type="hidden" name="id" value="<?= (int) $id ?>"><?php endif; ?>

    <div class="grid-2">
        <div class="form-grid">
            <label>รหัสครุภัณฑ์ <span class="req">*</span>
                <input name="asset_code" value="<?= e($asset['asset_code']) ?>" required maxlength="50">
            </label>
            <label>หมวดหมู่
                <select name="category_id"><?= options($cats, $asset['category_id'], '— เลือกหมวดหมู่ —') ?></select>
            </label>
            <label class="full">ชื่อครุภัณฑ์ <span class="req">*</span>
                <input name="name" value="<?= e($asset['name']) ?>" required maxlength="255">
            </label>
            <label>ยี่ห้อ <input name="brand" value="<?= e($asset['brand']) ?>" maxlength="100"></label>
            <label>รุ่น <input name="model" value="<?= e($asset['model']) ?>" maxlength="100"></label>
            <label>หมายเลขเครื่อง (Serial) <input name="serial_number" value="<?= e($asset['serial_number']) ?>" maxlength="100"></label>
            <label>สถานะ <select name="status"><?= options($statusOpts, $asset['status']) ?></select></label>
            <label>วันที่จัดซื้อ <input type="date" name="purchase_date" value="<?= e($asset['purchase_date']) ?>"></label>
            <label>ราคา (บาท) <input name="purchase_price" inputmode="decimal" value="<?= e($asset['purchase_price']) ?>" placeholder="0.00"></label>
            <label>หมดประกัน <input type="date" name="warranty_expire" value="<?= e($asset['warranty_expire']) ?>"></label>
            <label>ผู้ถือครอง
                <select name="holder_id"><?= options($users, $asset['holder_id'], '— ไม่มี (อยู่ที่พัสดุ) —') ?></select>
            </label>
            <label class="full">ที่ตั้ง / ห้อง
                <input name="location" value="<?= e($asset['location']) ?>" list="loc-list" maxlength="255" placeholder="พิมพ์หรือเลือกจากรายการ">
                <datalist id="loc-list"><?php foreach ($locs as $l): ?><option value="<?= e($l) ?>"><?php endforeach; ?></datalist>
            </label>
            <label>อาคาร <input name="building" value="<?= e($asset['building']) ?>" maxlength="100"></label>
            <label>ชั้น / ห้อง
                <span class="btn-row" style="flex-wrap:nowrap;margin-top:4px">
                    <input name="floor" value="<?= e($asset['floor']) ?>" maxlength="10" placeholder="ชั้น" style="margin:0">
                    <input name="room" value="<?= e($asset['room']) ?>" maxlength="50" placeholder="ห้อง" style="margin:0">
                </span>
            </label>
            <label class="full">รายละเอียด <textarea name="description" rows="2"><?= e($asset['description']) ?></textarea></label>
            <label class="full">หมายเหตุ <textarea name="notes" rows="2"><?= e($asset['notes']) ?></textarea></label>
        </div>

        <div>
            <label>รูปครุภัณฑ์</label>
            <div style="margin:6px 0 10px">
                <?php if ($asset['image']): ?>
                    <img id="img-preview" class="photo" src="<?= e(file_url($asset['image'])) ?>" alt="">
                <?php else: ?>
                    <img id="img-preview" class="photo hidden" alt="">
                    <div class="photo-empty"><?= icon('image') ?>&nbsp;ยังไม่มีรูป</div>
                <?php endif; ?>
            </div>
            <input type="file" name="image" accept="image/jpeg,image/png,image/webp" data-preview="img-preview" capture="environment">
            <span class="hint">JPG / PNG / WEBP ไม่เกิน 5 MB — ระบบจะย่อขนาดให้อัตโนมัติ</span>
            <?php if ($asset['image']): ?>
                <label class="check" style="margin-top:8px"><input type="checkbox" name="remove_image" value="1"> ลบรูปเดิม</label>
            <?php endif; ?>
        </div>
    </div>

    <div class="form-actions">
        <button class="btn btn-primary" type="submit"><?= icon('check') ?> บันทึก</button>
        <a class="btn" href="<?= e($id ? url('asset_view.php', ['id' => $id]) : url('assets.php')) ?>">ยกเลิก</a>
    </div>
</form>
<?php page_footer();
