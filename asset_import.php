<?php
require __DIR__ . '/inc/bootstrap.php';
require_role('admin', 'supply_officer', 'director');
$pdo = db();

// หัวคอลัมน์ที่รองรับ => ชื่อฟิลด์
$headerMap = [
    'รหัสครุภัณฑ์' => 'asset_code', 'asset_code' => 'asset_code',
    'ชื่อครุภัณฑ์' => 'name', 'name' => 'name',
    'หมวดหมู่' => 'category', 'category' => 'category',
    'ยี่ห้อ' => 'brand', 'brand' => 'brand',
    'รุ่น' => 'model', 'model' => 'model',
    'serial' => 'serial_number', 'serial_number' => 'serial_number',
    'วันที่จัดซื้อ' => 'purchase_date', 'purchase_date' => 'purchase_date',
    'ราคา' => 'purchase_price', 'purchase_price' => 'purchase_price',
    'ที่ตั้ง' => 'location', 'location' => 'location',
    'ชื่อผู้ใช้ผู้ถือครอง' => 'holder_username', 'holder_username' => 'holder_username',
    'สถานะ' => 'status', 'status' => 'status',
    'หมายเหตุ' => 'notes', 'notes' => 'notes',
];

// ดาวน์โหลดไฟล์ตัวอย่าง
if (get('template') === '1') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="asset_import_template.csv"');
    $o = fopen('php://output', 'w');
    fwrite($o, "\xEF\xBB\xBF");
    fputcsv($o, ['รหัสครุภัณฑ์', 'ชื่อครุภัณฑ์', 'หมวดหมู่', 'ยี่ห้อ', 'รุ่น', 'Serial', 'วันที่จัดซื้อ', 'ราคา', 'ที่ตั้ง', 'ชื่อผู้ใช้ผู้ถือครอง', 'สถานะ', 'หมายเหตุ']);
    fputcsv($o, ['7440-001-0001/68', 'เครื่องคอมพิวเตอร์ตั้งโต๊ะ', 'ครุภัณฑ์คอมพิวเตอร์', 'Dell', 'OptiPlex 7010', 'ABC123', '15/01/2568', '25000', 'ห้องธุรการ', 'somchai', 'ใช้งานปกติ', '']);
    fclose($o);
    exit;
}

function parse_import_date($v)
{
    $v = trim((string) $v);
    if ($v === '') return null;
    if (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})$/', $v, $m)) {
        $y = (int) $m[1]; $mo = (int) $m[2]; $d = (int) $m[3];
    } elseif (preg_match('#^(\d{1,2})[/.-](\d{1,2})[/.-](\d{4})$#', $v, $m)) {
        $d = (int) $m[1]; $mo = (int) $m[2]; $y = (int) $m[3];
    } else {
        return null;
    }
    if ($y > 2400) $y -= 543;
    return checkdate($mo, $d, $y) ? sprintf('%04d-%02d-%02d', $y, $mo, $d) : null;
}

$result = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $f = $_FILES['file'] ?? null;
    $mode = post('mode') === 'upsert' ? 'upsert' : 'insert';
    if (!$f || ($f['error'] ?? 1) !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) {
        flash('error', 'กรุณาเลือกไฟล์ CSV');
        redirect('asset_import.php');
    }
    if ($f['size'] > 10 * 1048576) {
        flash('error', 'ไฟล์ต้องมีขนาดไม่เกิน 10 MB');
        redirect('asset_import.php');
    }
    $ext = strtolower(pathinfo($f['name'], PATHINFO_EXTENSION));
    if ($ext !== 'csv') {
        flash('error', 'รองรับเฉพาะไฟล์ .csv (ใน Excel เลือก บันทึกเป็น → CSV UTF-8)');
        redirect('asset_import.php');
    }

    $raw = file_get_contents($f['tmp_name']);
    if (strncmp($raw, "\xEF\xBB\xBF", 3) === 0) $raw = substr($raw, 3);
    if (!mb_check_encoding($raw, 'UTF-8')) {
        $raw = mb_convert_encoding($raw, 'UTF-8', 'TIS-620, Windows-874');
    }
    $fh = fopen('php://temp', 'r+');
    fwrite($fh, $raw);
    rewind($fh);

    $header = fgetcsv($fh);
    $cols = [];
    foreach ((array) $header as $i => $h) {
        $key = mb_strtolower(trim((string) $h));
        foreach ($headerMap as $label => $field) {
            if (mb_strtolower($label) === $key) $cols[$i] = $field;
        }
    }
    if (!in_array('asset_code', $cols, true) || !in_array('name', $cols, true)) {
        flash('error', 'ไม่พบคอลัมน์ "รหัสครุภัณฑ์" และ "ชื่อครุภัณฑ์" ในแถวแรกของไฟล์ — กรุณาใช้ไฟล์ตัวอย่าง');
        redirect('asset_import.php');
    }

    $cats = array_change_key_case($pdo->query('SELECT name, id FROM asset_categories')->fetchAll(PDO::FETCH_KEY_PAIR), CASE_LOWER);
    $users = $pdo->query('SELECT LOWER(username), id FROM users')->fetchAll(PDO::FETCH_KEY_PAIR);
    $statusByLabel = [];
    foreach (asset_statuses() as $k => $s) { $statusByLabel[$s[0]] = $k; $statusByLabel[$k] = $k; }

    $find = $pdo->prepare('SELECT id FROM assets WHERE asset_code = ?');
    $ins = $pdo->prepare('INSERT INTO assets (asset_code, name, category_id, brand, model, serial_number, purchase_date, purchase_price, location, holder_id, status, notes) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)');
    $upd = $pdo->prepare('UPDATE assets SET name=?, category_id=?, brand=?, model=?, serial_number=?, purchase_date=?, purchase_price=?, location=?, holder_id=?, status=?, notes=? WHERE id=?');
    $newCat = $pdo->prepare('INSERT INTO asset_categories (name) VALUES (?)');

    $result = ['total' => 0, 'new' => 0, 'updated' => 0, 'skipped' => 0, 'errors' => []];
    $line = 1;
    $pdo->beginTransaction();
    try {
        while (($row = fgetcsv($fh)) !== false) {
            $line++;
            if (count(array_filter($row, function ($v) { return trim((string) $v) !== ''; })) === 0) continue;
            $result['total']++;
            $d = [];
            foreach ($cols as $i => $field) {
                $d[$field] = mb_substr(trim((string) ($row[$i] ?? '')), 0, 255);
                if ($d[$field] !== '' && $d[$field][0] === "'") $d[$field] = substr($d[$field], 1);
            }
            if (($d['asset_code'] ?? '') === '' || ($d['name'] ?? '') === '') {
                $result['errors'][] = "แถว $line: ไม่มีรหัสหรือชื่อครุภัณฑ์";
                continue;
            }
            $catId = null;
            if (!empty($d['category'])) {
                $ck = mb_strtolower($d['category']);
                if (!isset($cats[$ck])) {
                    $newCat->execute([$d['category']]);
                    $cats[$ck] = (int) $pdo->lastInsertId();
                }
                $catId = $cats[$ck];
            }
            $holderId = null;
            if (!empty($d['holder_username'])) {
                $holderId = $users[mb_strtolower($d['holder_username'])] ?? null;
                if (!$holderId) $result['errors'][] = "แถว $line: ไม่พบชื่อผู้ใช้ \"{$d['holder_username']}\" (นำเข้าโดยไม่ระบุผู้ถือครอง)";
            }
            $status = $statusByLabel[$d['status'] ?? ''] ?? 'active';
            $vals = [
                $d['name'], $catId, ($d['brand'] ?? '') ?: null, ($d['model'] ?? '') ?: null, ($d['serial_number'] ?? '') ?: null,
                parse_import_date($d['purchase_date'] ?? ''), money_or_zero($d['purchase_price'] ?? 0), ($d['location'] ?? '') ?: null,
                $holderId, $status, ($d['notes'] ?? '') ?: null,
            ];
            $find->execute([$d['asset_code']]);
            $existing = $find->fetchColumn();
            if ($existing) {
                if ($mode === 'upsert') {
                    $upd->execute(array_merge($vals, [$existing]));
                    $result['updated']++;
                } else {
                    $result['skipped']++;
                }
            } else {
                $ins->execute(array_merge([$d['asset_code']], $vals));
                $result['new']++;
            }
        }
        $pdo->commit();
        log_activity(uid(), 'asset_import', "นำเข้าครุภัณฑ์: ใหม่ {$result['new']}, ปรับปรุง {$result['updated']}, ข้าม {$result['skipped']}");
    } catch (Throwable $e) {
        $pdo->rollBack();
        error_log('[parcel2] import: ' . $e->getMessage());
        $result = null;
        flash('error', 'นำเข้าไม่สำเร็จ ไม่มีข้อมูลถูกบันทึก — กรุณาตรวจสอบไฟล์ (แถวที่ ' . $line . ')');
        redirect('asset_import.php');
    }
    fclose($fh);
}

page_header('นำเข้าครุภัณฑ์จากไฟล์', 'assets', 'ทะเบียนครุภัณฑ์');
?>
<div class="page-actions"><a class="btn" href="<?= e(url('assets.php')) ?>">‹ กลับทะเบียนครุภัณฑ์</a></div>

<?php if ($result): ?>
<div class="card">
    <?= card_head('ผลการนำเข้า') ?>
    <div class="grid-4">
        <div class="stat"><small>แถวทั้งหมด</small><b><?= $result['total'] ?></b></div>
        <div class="stat ok"><small>เพิ่มใหม่</small><b><?= $result['new'] ?></b></div>
        <div class="stat gold"><small>ปรับปรุง</small><b><?= $result['updated'] ?></b></div>
        <div class="stat bad"><small>ข้าม (รหัสซ้ำ)</small><b><?= $result['skipped'] ?></b></div>
    </div>
    <?php if ($result['errors']): ?>
        <div class="note warn" style="margin-top:14px"><b>ข้อควรตรวจสอบ</b><br><?= implode('<br>', array_map('e', array_slice($result['errors'], 0, 50))) ?></div>
    <?php endif; ?>
</div>
<?php endif; ?>

<div class="grid-2" style="margin-top:16px">
    <form class="card" method="post" enctype="multipart/form-data">
        <?= card_head('เลือกไฟล์') ?>
        <?= csrf_field() ?>
        <label>ไฟล์ CSV <span class="req">*</span>
            <input type="file" name="file" accept=".csv,text/csv" required>
        </label>
        <div style="margin-top:14px">
            <label class="check"><input type="radio" name="mode" value="insert" checked> เพิ่มเฉพาะรายการใหม่ (ข้ามรหัสที่มีอยู่แล้ว)</label>
            <label class="check"><input type="radio" name="mode" value="upsert"> เพิ่มรายการใหม่ และปรับปรุงรายการที่มีรหัสซ้ำ</label>
        </div>
        <div class="form-actions">
            <button class="btn btn-primary" type="submit"><?= icon('upload') ?> นำเข้า</button>
            <a class="btn" href="?template=1"><?= icon('download') ?> ดาวน์โหลดไฟล์ตัวอย่าง</a>
        </div>
    </form>
    <div class="card">
        <?= card_head('วิธีเตรียมไฟล์') ?>
        <ol style="margin:0;padding-left:20px;line-height:1.9">
            <li>ดาวน์โหลด <b>ไฟล์ตัวอย่าง</b> แล้วเปิดด้วย Excel</li>
            <li>กรอกข้อมูล 1 แถวต่อ 1 รายการ (ต้องมี <b>รหัสครุภัณฑ์</b> และ <b>ชื่อครุภัณฑ์</b>)</li>
            <li>วันที่ใช้รูปแบบ วัน/เดือน/ปี พ.ศ. เช่น 15/01/2568</li>
            <li>หมวดหมู่ที่ยังไม่มี ระบบจะสร้างให้อัตโนมัติ</li>
            <li>บันทึกไฟล์เป็น <b>CSV UTF-8 (คั่นด้วยจุลภาค)</b> แล้วนำเข้าที่นี่</li>
        </ol>
        <p class="muted small">ไฟล์ที่ได้จากปุ่ม "ส่งออก Excel (CSV)" ในหน้าทะเบียน สามารถแก้ไขแล้วนำเข้ากลับได้ทันที</p>
    </div>
</div>
<?php page_footer();
