<?php
require __DIR__ . '/inc/bootstrap.php';
require __DIR__ . '/inc/procurement_docs.php';
require_login();
$pdo = db();
$officer = is_officer();
$seeAll = has_role('admin', 'supply_officer', 'director', 'department_head');

/** ฟิลด์ข้อความ/วันที่/ตัวเลขของรายการจัดซื้อจัดจ้าง (ชื่อคอลัมน์ => [ชนิด, ความยาว]) */
function proc_fields()
{
    return [
        'doc_no' => ['text', 50], 'subject' => ['text', 255], 'repair_reason' => ['text', 3000], 'buy_reason' => ['text', 3000], 'spec_detail' => ['text', 5000],
        'vendor_name' => ['text', 255], 'vendor_address' => ['text', 500], 'vendor_tax_id' => ['text', 20], 'vendor_phone' => ['text', 50],
        'budget_source' => ['text', 255], 'reference_source' => ['text', 255], 'warranty' => ['text', 255], 'penalty_rate' => ['text', 100],
        'po_no' => ['text', 50], 'receipt_no' => ['text', 50],
        'doc_date' => ['date'], 'due_date' => ['date'], 'po_date' => ['date'], 'approve_date' => ['date'], 'invoice_date' => ['date'], 'inspect_date' => ['date'],
        'reference_price' => ['money'],
        'inspector_id' => ['int'], 'inspector2_id' => ['int'], 'inspector3_id' => ['int'], 'supply_officer_id' => ['int'], 'head_officer_id' => ['int'],
        'director_id' => ['int'], 'chief_id' => ['int'],
        'is_sme' => ['flag'], 'is_local_made' => ['flag'],
    ];
}

function proc_load($id)
{
    $st = db()->prepare('SELECT p.*, r.full_name AS requester_name FROM procurements p LEFT JOIN users r ON r.id = p.requester_id WHERE p.id = ?');
    $st->execute([(int) $id]);
    $p = $st->fetch();
    if ($p) {
        $it = db()->prepare('SELECT pi.*, a.asset_code FROM procurement_items pi LEFT JOIN assets a ON a.id = pi.asset_id WHERE pi.procurement_id = ? ORDER BY pi.id');
        $it->execute([(int) $id]);
        $p['items'] = $it->fetchAll();
    }
    return $p;
}

function fiscal_year_of($date)
{
    $ts = strtotime($date ?: 'now');
    $y = (int) date('Y', $ts) + 543;
    return (int) date('n', $ts) >= 10 ? $y + 1 : $y;
}

function user_name($id)
{
    if (!$id) return '-';
    $st = db()->prepare('SELECT full_name FROM users WHERE id = ?');
    $st->execute([(int) $id]);
    return $st->fetchColumn() ?: '-';
}

// =====================================================================
// ดูรายละเอียด + ส่งออกเอกสาร
// =====================================================================
if (get('view')) {
    $p = proc_load(get('view'));
    if (!$p || (!$seeAll && (int) $p['requester_id'] !== uid())) {
        flash('error', 'ไม่พบรายการ หรือคุณไม่มีสิทธิ์ดู');
        redirect('procurement.php');
    }
    $canEdit = $officer || ((int) $p['requester_id'] === uid() && in_array($p['status'], ['draft', 'pending'], true));
    $docs = procurement_doc_list($p['type']);
    $missing = [];
    if (!$p['supply_officer_id']) $missing[] = 'เจ้าหน้าที่พัสดุ';
    if (!$p['director_id']) $missing[] = 'ผู้มีอำนาจอนุมัติ';
    if ($p['type'] !== 'cash' && !$p['inspector_id']) $missing[] = 'ผู้ตรวจรับพัสดุ';
    if ($p['type'] !== 'cash' && !$p['vendor_name']) $missing[] = 'ชื่อผู้ขาย/ผู้รับจ้าง';
    if (!settings('doc_unit')) $missing[] = 'ค่าตั้งเอกสารราชการ (เมนูตั้งค่าระบบ)';
    page_header($p['doc_no'], 'procurement', procurement_types()[$p['type']] ?? 'จัดซื้อ/จัดจ้าง');
    ?>
    <div class="page-actions">
        <a class="btn" href="<?= e(url('procurement.php')) ?>">‹ กลับ</a>
        <?php if ($canEdit): ?>
            <a class="btn" href="<?= e(url('procurement_form.php', ['id' => $p['id']])) ?>"><?= icon('edit') ?> แก้ไข / กรอกข้อมูลเอกสาร</a>
            <form method="post" action="<?= e(url('procurement.php')) ?>" class="inline" data-confirm="ลบรายการ <?= e($p['doc_no']) ?>?" data-confirm-ok="ลบ" data-danger>
                <?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int) $p['id'] ?>">
                <button class="btn btn-danger" type="submit"><?= icon('trash') ?> ลบ</button>
            </form>
        <?php endif; ?>
    </div>

    <div class="card">
        <?= card_head('เอกสาร Word (หนังสือ / บันทึกข้อความ)', '<a class="btn btn-primary btn-sm" href="' . e(url('procurement_print.php', ['id' => $p['id']])) . '">' . icon('download') . ' ดาวน์โหลดทั้งชุด (' . count($docs) . ' ฉบับ)</a>') ?>
        <?php if ($missing): ?>
            <div class="note warn" style="margin-bottom:12px">ยังไม่ได้ระบุ: <?= e(implode(', ', $missing)) ?> — เอกสารจะเว้นช่องว่างไว้ให้เติมเอง <?php if ($canEdit): ?><a href="<?= e(url('procurement_form.php', ['id' => $p['id']])) ?>">กรอกข้อมูล</a><?php endif; ?></div>
        <?php endif; ?>
        <div class="table-wrap"><table><tbody>
            <?php $n = 0; foreach ($docs as $key => $label): $n++; ?>
                <tr><td style="width:40px" class="code"><?= $n ?></td><td><?= icon('file') ?> <?= e($label) ?></td>
                    <td class="actions"><a class="btn btn-sm" href="<?= e(url('procurement_print.php', ['id' => $p['id'], 'doc' => $key])) ?>"><?= icon('download') ?> Word</a></td></tr>
            <?php endforeach; ?>
        </tbody></table></div>
        <p class="hint">เอกสารจัดรูปแบบตามระเบียบงานสารบรรณ (ครุฑ, ฟอนต์ <?= e(settings('doc_font') ?: 'TH SarabunIT๙') ?> 16 pt, ขอบ 3/2/2.5 ซม.) — เปิดแก้ไขต่อใน Microsoft Word ได้ทันที</p>
    </div>

    <div class="grid-2" style="margin-top:16px">
        <div class="card">
            <?= card_head('ข้อมูลทั่วไป', status_badge(procurement_statuses(), $p['status'])) ?>
            <dl class="dl">
                <dt>ประเภท</dt><dd><?= e(procurement_types()[$p['type']] ?? $p['type']) ?></dd>
                <dt>เลขที่หนังสือ</dt><dd><?= e($p['doc_no']) ?></dd>
                <dt>วันที่เอกสาร</dt><dd><?= e(thai_date($p['doc_date'])) ?> (ปีงบ <?= e($p['fiscal_year']) ?>)</dd>
                <dt>เรื่อง</dt><dd><?= e($p['subject']) ?></dd>
                <?php if ($p['repair_reason']): ?><dt>เหตุผลความจำเป็น</dt><dd><?= nl2br(e($p['repair_reason'])) ?></dd><?php endif; ?>
                <?php if ($p['buy_reason']): ?><dt>เหตุผลความจำเป็น</dt><dd><?= nl2br(e($p['buy_reason'])) ?></dd><?php endif; ?>
                <dt>วงเงิน</dt><dd><?= money($p['total_amount']) ?> บาท<?php if ($p['reference_price']): ?> (ราคากลาง <?= money($p['reference_price']) ?>)<?php endif; ?></dd>
                <dt>กำหนดส่งมอบ</dt><dd><?= e(thai_date($p['due_date'])) ?></dd>
                <dt>ผู้ขอ</dt><dd><?= e($p['requester_name']) ?></dd>
                <?php if ($p['repair_detail']): ?><dt>บันทึกผล</dt><dd><?= nl2br(e($p['repair_detail'])) ?></dd><?php endif; ?>
            </dl>
        </div>
        <div class="card">
            <?= card_head('ผู้ขาย / ผู้รับจ้าง และผู้เกี่ยวข้อง') ?>
            <dl class="dl">
                <dt>ผู้ขาย/ผู้รับจ้าง</dt><dd><?= e($p['vendor_name'] ?: '-') ?><?php if ($p['vendor_address']): ?><br><span class="muted small"><?= e($p['vendor_address']) ?></span><?php endif; ?></dd>
                <dt>ใบสั่งซื้อ/จ้าง</dt><dd><?= e($p['po_no'] ?: '-') ?> <?= $p['po_date'] ? '· ' . e(thai_date($p['po_date'])) : '' ?></dd>
                <dt>ใบส่งของ/ใบเสร็จ</dt><dd><?= e($p['receipt_no'] ?: '-') ?> <?= $p['invoice_date'] ? '· ' . e(thai_date($p['invoice_date'])) : '' ?></dd>
                <dt>เจ้าหน้าที่พัสดุ</dt><dd><?= e(user_name($p['supply_officer_id'])) ?></dd>
                <dt>หัวหน้าเจ้าหน้าที่</dt><dd><?= e(user_name($p['head_officer_id'])) ?></dd>
                <dt>ผู้มีอำนาจอนุมัติ</dt><dd><?= e(user_name($p['director_id'])) ?></dd>
                <dt>หัวหน้าส่วนราชการ</dt><dd><?= e(user_name($p['chief_id'])) ?></dd>
                <dt>ผู้ตรวจรับพัสดุ</dt><dd><?= e(implode(', ', array_filter([user_name($p['inspector_id']), $p['inspector2_id'] ? user_name($p['inspector2_id']) : '', $p['inspector3_id'] ? user_name($p['inspector3_id']) : '']))) ?></dd>
            </dl>
        </div>
    </div>
    <div class="card">
        <?= card_head('รายการ') ?>
        <div class="table-wrap"><table>
            <thead><tr><th>#</th><th>รายการ</th><th class="num">จำนวน</th><th>หน่วย</th><th class="num">ราคา/หน่วย</th><th class="num">รวม</th></tr></thead>
            <tbody>
            <?php foreach ($p['items'] as $i => $it): ?>
                <tr><td><?= $i + 1 ?></td><td><?= e($it['item_name']) ?><?php if ($it['spec'] || $it['asset_code']): ?><span class="sub"><?= e(trim($it['spec'] . ' ' . $it['asset_code'])) ?></span><?php endif; ?></td>
                    <td class="num"><?= number_format($it['quantity']) ?></td><td><?= e($it['unit']) ?></td><td class="num"><?= money($it['unit_price']) ?></td><td class="num"><?= money($it['total_price']) ?></td></tr>
            <?php endforeach; ?>
            </tbody>
            <tfoot><tr><td colspan="5" class="num"><b>รวมทั้งสิ้น (<?= e(baht_text($p['total_amount'])) ?>)</b></td><td class="num"><b><?= money($p['total_amount']) ?></b></td></tr></tfoot>
        </table></div>
    </div>
    <?php
    page_footer();
    exit;
}

// =====================================================================
// สร้าง / แก้ไข
// =====================================================================
$id = int_or_null(get('id', post('id')));
$p = array_fill_keys(array_keys(proc_fields()), null);
$p = array_merge($p, ['type' => isset(procurement_types()[get('type')]) ? get('type') : 'repair', 'doc_date' => date('Y-m-d'), 'requester_id' => uid(),
    'status' => 'pending', 'items' => [], 'is_sme' => 0, 'is_local_made' => 1, 'budget_source' => settings('budget_default'),
    'warranty' => 'รับประกันความชำรุดบกพร่องไม่น้อยกว่า 1 ปี', 'penalty_rate' => 'ร้อยละ 0.20 ต่อวัน ของราคาพัสดุที่ยังไม่ได้รับมอบ แต่ไม่ต่ำกว่าวันละ 100 บาท']);
if (!$id && is_officer()) $p['supply_officer_id'] = uid();
if ($id) {
    $p = proc_load($id);
    if (!$p || !($officer || ((int) $p['requester_id'] === uid() && in_array($p['status'], ['draft', 'pending'], true)))) {
        flash('error', 'แก้ไขรายการนี้ไม่ได้');
        redirect('procurement.php');
    }
}

$errors = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $p['type'] = isset(procurement_types()[post('type')]) ? post('type') : 'repair';
    foreach (proc_fields() as $f => $def) {
        $v = post($f);
        switch ($def[0]) {
            case 'text': $p[$f] = mb_substr((string) $v, 0, $def[1]); break;
            case 'date': $p[$f] = date_or_null($v); break;
            case 'money': $p[$f] = $v === '' ? null : money_or_zero($v); break;
            case 'int': $p[$f] = int_or_null($v); break;
            case 'flag': $p[$f] = $v === '1' ? 1 : 0; break;
        }
    }
    if ($p['type'] === 'repair') $p['buy_reason'] = ''; else $p['repair_reason'] = '';
    $requester = ($officer && int_or_null(post('requester_id'))) ? (int) post('requester_id') : ($id ? (int) $p['requester_id'] : uid());
    $p['status'] = post('save_as') === 'draft' ? 'draft' : ($id && $p['status'] !== 'draft' ? $p['status'] : 'pending');

    $items = [];
    foreach ((array) ($_POST['item_name'] ?? []) as $i => $name) {
        $name = mb_substr(trim((string) $name), 0, 255);
        if ($name === '') continue;
        $qty = max(1, (int) ($_POST['item_qty'][$i] ?? 1));
        $price = money_or_zero($_POST['item_price'][$i] ?? 0);
        $items[] = ['asset_id' => int_or_null($_POST['item_asset_id'][$i] ?? null), 'item_name' => $name, 'quantity' => $qty,
            'unit' => mb_substr(trim((string) ($_POST['item_unit'][$i] ?? '')), 0, 50), 'spec' => mb_substr(trim((string) ($_POST['item_spec'][$i] ?? '')), 0, 2000),
            'unit_price' => $price, 'total_price' => round($qty * $price, 2)];
    }
    $p['items'] = $items;

    if ($p['doc_no'] === '') $errors[] = 'กรุณากรอกเลขที่หนังสือ';
    if (!$p['doc_date']) $errors[] = 'กรุณาระบุวันที่เอกสาร';
    if ($p['subject'] === '') $errors[] = 'กรุณากรอกเรื่อง';
    if (!$items) $errors[] = 'กรุณาเพิ่มรายการอย่างน้อย 1 รายการ';

    if (!$errors) {
        $total = array_sum(array_column($items, 'total_price'));
        $cols = ['type', 'fiscal_year', 'requester_id', 'total_amount', 'status'];
        $vals = [$p['type'], (string) fiscal_year_of($p['doc_date']), $requester, $total, $p['status']];
        foreach (proc_fields() as $f => $def) {
            $cols[] = $f;
            $v = $p[$f];
            $vals[] = ($def[0] === 'text' && $v === '') ? null : $v;
        }
        $pdo->beginTransaction();
        if ($id) {
            $set = implode(', ', array_map(function ($c) { return "$c = ?"; }, $cols));
            $pdo->prepare("UPDATE procurements SET $set WHERE id = ?")->execute(array_merge($vals, [$id]));
            $pdo->prepare('DELETE FROM procurement_items WHERE procurement_id = ?')->execute([$id]);
        } else {
            $pdo->prepare('INSERT INTO procurements (' . implode(', ', $cols) . ') VALUES (' . implode(', ', array_fill(0, count($cols), '?')) . ')')->execute($vals);
            $id = (int) $pdo->lastInsertId();
        }
        $ins = $pdo->prepare('INSERT INTO procurement_items (procurement_id, asset_id, item_name, quantity, unit, spec, unit_price, total_price) VALUES (?,?,?,?,?,?,?,?)');
        foreach ($items as $it) {
            $ins->execute([$id, $it['asset_id'], $it['item_name'], $it['quantity'], $it['unit'] ?: null, $it['spec'] ?: null, $it['unit_price'], $it['total_price']]);
            if ($p['type'] === 'repair' && $it['asset_id']) {
                $pdo->prepare("UPDATE assets SET status = 'damaged' WHERE id = ? AND status = 'active'")->execute([$it['asset_id']]);
            }
        }
        $pdo->commit();
        log_activity(uid(), 'procurement_save', "บันทึกรายการจัดซื้อ/จ้าง {$p['doc_no']}");
        if ($p['status'] === 'pending' && !$officer) {
            notify_officers('รายการจัดซื้อ/จัดจ้างใหม่', "{$p['doc_no']} {$p['subject']}", 'procurement_form.php?view=' . $id);
        }
        flash('success', 'บันทึกเรียบร้อย — ดาวน์โหลดเอกสาร Word ได้ที่หน้านี้');
        redirect('procurement_form.php', ['view' => $id]);
    }
}

$users = $pdo->query("SELECT id, CONCAT(full_name, CASE WHEN position IS NULL OR position = '' THEN '' ELSE CONCAT(' — ', position) END) FROM users WHERE status = 1 ORDER BY full_name")->fetchAll(PDO::FETCH_KEY_PAIR);
$vendors = $pdo->query("SELECT DISTINCT vendor_name FROM procurements WHERE vendor_name IS NOT NULL AND vendor_name <> '' ORDER BY vendor_name")->fetchAll(PDO::FETCH_COLUMN);
$units = [];
try { $units = $pdo->query('SELECT type_volume FROM type_volume ORDER BY type_volume')->fetchAll(PDO::FETCH_COLUMN); } catch (Throwable $e) { }
$type = $p['type'];
if (!$p['items']) $p['items'] = [['asset_id' => null, 'asset_code' => '', 'item_name' => '', 'quantity' => 1, 'unit' => '', 'spec' => '', 'unit_price' => '']];

page_header(($id ? 'แก้ไข: ' : '') . (procurement_types()[$type] ?? ''), 'procurement', 'จัดซื้อ / จัดจ้าง');
$assetApi = url('api.php', ['action' => 'asset_search']);
$f = function ($k) use ($p) { return e($p[$k] ?? ''); };
$itemRow = function ($it) use ($assetApi) {
    return '<tr>
        <td><div class="ac-wrap"><input name="item_name[]" value="' . e($it['item_name']) . '" placeholder="ชื่อรายการ หรือพิมพ์เพื่อค้นหาครุภัณฑ์" data-asset-search data-asset-name data-api="' . e($assetApi) . '" autocomplete="off">
            <input type="hidden" name="item_asset_id[]" value="' . e($it['asset_id']) . '" data-asset-id></div>
            <input name="item_spec[]" value="' . e($it['spec'] ?? '') . '" placeholder="รายละเอียด/สเปก (ถ้ามี)" style="margin-top:4px;min-height:30px;font-size:14px"></td>
        <td><input type="number" name="item_qty[]" min="1" value="' . e($it['quantity']) . '" data-qty></td>
        <td><input name="item_unit[]" value="' . e($it['unit'] ?? '') . '" list="dl-units" placeholder="หน่วย"></td>
        <td><input name="item_price[]" inputmode="decimal" value="' . e($it['unit_price']) . '" data-price></td>
        <td class="num" data-line-total>0.00</td>
        <td><button class="btn btn-sm btn-danger" type="button" data-remove-row title="ลบแถว">×</button></td>
    </tr>';
};
?>
<?php if ($errors): ?><div class="flash flash-error"><?= icon('alert') ?><span><?= implode('<br>', array_map('e', $errors)) ?></span></div><?php endif; ?>

<form method="post">
    <?= csrf_field() ?>
    <?php if ($id): ?><input type="hidden" name="id" value="<?= (int) $id ?>"><?php endif; ?>

    <div class="card">
        <?= card_head('1. ข้อมูลทั่วไป (รายงานขอซื้อ/ขอจ้าง)') ?>
        <div class="form-grid cols-3">
            <label>ประเภท <select name="type"><?= options(procurement_types(), $type) ?></select></label>
            <label>เลขที่หนังสือ <span class="req">*</span><input name="doc_no" value="<?= $f('doc_no') ?>" required maxlength="50" placeholder="เช่น 86/2569"></label>
            <label>วันที่เอกสาร <span class="req">*</span><input type="date" name="doc_date" value="<?= $f('doc_date') ?>" required></label>
            <label class="full">เรื่อง <span class="req">*</span><input name="subject" value="<?= $f('subject') ?>" required maxlength="255" placeholder="เช่น ขออนุมัติจ้างซ่อมแซมเครื่องคอมพิวเตอร์ / รายงานขอซื้อวัสดุสำนักงาน"></label>
            <label class="full" data-show-when="type=repair">เหตุผลและความจำเป็น / อาการชำรุด<textarea name="repair_reason" rows="3"><?= $f('repair_reason') ?></textarea></label>
            <label class="full" data-show-when="type=credit,cash">เหตุผลและความจำเป็น<textarea name="buy_reason" rows="3"><?= $f('buy_reason') ?></textarea></label>
            <label class="full">รายละเอียดของพัสดุ / ขอบเขตงาน <span class="hint" style="display:inline">(เว้นว่าง = ใช้รายการด้านล่าง)</span><textarea name="spec_detail" rows="2"><?= $f('spec_detail') ?></textarea></label>
            <label class="full">แหล่งเงิน / วงเงินงบประมาณ<input name="budget_source" value="<?= $f('budget_source') ?>" maxlength="255" placeholder="เช่น เงินงบประมาณประจำปีงบประมาณ พ.ศ. 2569 ค่าใช้จ่ายด้านบริหารจัดการ"></label>
            <label>ราคากลาง (บาท) <span class="hint" style="display:inline">(ว่าง = เท่ากับวงเงิน)</span><input name="reference_price" inputmode="decimal" value="<?= $f('reference_price') ?>"></label>
            <label>แหล่งที่มาของราคากลาง<input name="reference_source" value="<?= $f('reference_source') ?>" maxlength="255" placeholder="เช่น การสืบราคาจากท้องตลาด"></label>
            <label>กำหนดส่งมอบภายในวันที่<input type="date" name="due_date" value="<?= $f('due_date') ?>"></label>
            <?php if ($officer): ?><label>ผู้ขอ<select name="requester_id"><?= options($users, $p['requester_id']) ?></select></label><?php endif; ?>
        </div>
    </div>

    <div class="card">
        <?= card_head('2. รายการพัสดุ / ครุภัณฑ์', '<button class="btn btn-sm" type="button" data-add-row="tpl-item" data-target="items">' . icon('plus') . ' เพิ่มรายการ</button>') ?>
        <p class="hint" style="margin-top:-6px">งานซ่อม: พิมพ์รหัสหรือชื่อเพื่อเลือกครุภัณฑ์ในระบบ ระบบจะตั้งสถานะเป็น "ชำรุด/ส่งซ่อม" และคืนสถานะเมื่องานเสร็จ</p>
        <div class="table-wrap" data-calc>
            <table>
                <thead><tr><th style="min-width:280px">รายการ</th><th style="width:100px">จำนวน</th><th style="width:110px">หน่วย</th><th style="width:140px">ราคา/หน่วย</th><th class="num" style="width:120px">รวม</th><th style="width:46px"></th></tr></thead>
                <tbody id="items"><?php foreach ($p['items'] as $it) echo $itemRow($it); ?></tbody>
                <tfoot><tr><td colspan="4" class="num"><b>รวมทั้งสิ้น (บาท)</b></td><td class="num"><b data-grand-total>0.00</b></td><td></td></tr></tfoot>
            </table>
        </div>
        <template id="tpl-item"><?= $itemRow(['asset_id' => null, 'item_name' => '', 'quantity' => 1, 'unit' => '', 'spec' => '', 'unit_price' => '']) ?></template>
        <datalist id="dl-units"><?php foreach ($units as $u): ?><option value="<?= e($u) ?>"><?php endforeach; ?></datalist>
    </div>

    <div class="card">
        <?= card_head('3. ผู้ขาย / ผู้รับจ้าง และเงื่อนไข') ?>
        <div class="form-grid cols-3">
            <label class="full">ชื่อผู้ขาย / ผู้รับจ้าง<input name="vendor_name" value="<?= $f('vendor_name') ?>" list="dl-vendors" maxlength="255" placeholder="เช่น ห้างหุ้นส่วนจำกัด ..."></label>
            <label class="full">ที่อยู่<input name="vendor_address" value="<?= $f('vendor_address') ?>" maxlength="500"></label>
            <label>เลขประจำตัวผู้เสียภาษี<input name="vendor_tax_id" value="<?= $f('vendor_tax_id') ?>" maxlength="20" inputmode="numeric"></label>
            <label>โทรศัพท์<input name="vendor_phone" value="<?= $f('vendor_phone') ?>" maxlength="50"></label>
            <label>ประเภทผู้ประกอบการ<select name="is_sme"><?= options(['0' => 'ไม่เป็น SMEs', '1' => 'เป็น SMEs'], (string) (int) $p['is_sme']) ?></select></label>
            <label>การรับประกัน<input name="warranty" value="<?= $f('warranty') ?>" maxlength="255"></label>
            <label>อัตราค่าปรับ<input name="penalty_rate" value="<?= $f('penalty_rate') ?>" maxlength="100"></label>
            <label>แหล่งผลิตพัสดุ<select name="is_local_made"><?= options(['1' => 'ผลิตภายในประเทศ', '0' => 'ผลิต/นำเข้าจากต่างประเทศ'], (string) (int) $p['is_local_made']) ?></select></label>
        </div>
        <datalist id="dl-vendors"><?php foreach ($vendors as $v): ?><option value="<?= e($v) ?>"><?php endforeach; ?></datalist>
    </div>

    <div class="card">
        <?= card_head('4. ผู้ลงนามและผู้ตรวจรับพัสดุ') ?>
        <div class="form-grid">
            <label>เจ้าหน้าที่พัสดุ (ผู้เสนอ)<select name="supply_officer_id"><?= options($users, $p['supply_officer_id'], '— เลือก —') ?></select></label>
            <label>หัวหน้าเจ้าหน้าที่ (ผู้กลั่นกรอง)<select name="head_officer_id"><?= options($users, $p['head_officer_id'], '— เลือก —') ?></select></label>
            <label>ผู้มีอำนาจอนุมัติ<select name="director_id"><?= options($users, $p['director_id'], '— เลือก —') ?></select></label>
            <label>หัวหน้าส่วนราชการ (ผู้ให้ความเห็นชอบ)<select name="chief_id"><?= options($users, $p['chief_id'], '— ไม่มี —') ?></select></label>
            <label data-show-when="type=repair,credit">ผู้ตรวจรับพัสดุ / ประธานกรรมการ<select name="inspector_id"><?= options($users, $p['inspector_id'], '— เลือก —') ?></select></label>
            <label data-show-when="type=repair,credit">กรรมการตรวจรับ คนที่ 2 <span class="hint" style="display:inline">(วงเงินเกิน 1 แสนบาท)</span><select name="inspector2_id"><?= options($users, $p['inspector2_id'], '— ไม่มี —') ?></select></label>
            <label data-show-when="type=repair,credit">กรรมการตรวจรับ คนที่ 3<select name="inspector3_id"><?= options($users, $p['inspector3_id'], '— ไม่มี —') ?></select></label>
        </div>
    </div>

    <div class="card">
        <?= card_head('5. ขั้นตอนหลังอนุมัติ (กรอกเมื่อถึงขั้นตอน)') ?>
        <div class="form-grid cols-3">
            <label data-show-when="type=repair,credit">วันที่รายงานผลการพิจารณา/ประกาศผู้ชนะ<input type="date" name="approve_date" value="<?= $f('approve_date') ?>"></label>
            <label data-show-when="type=repair,credit">เลขที่ใบสั่งซื้อ/สั่งจ้าง<input name="po_no" value="<?= $f('po_no') ?>" maxlength="50"></label>
            <label data-show-when="type=repair,credit">วันที่ใบสั่งซื้อ/สั่งจ้าง<input type="date" name="po_date" value="<?= $f('po_date') ?>"></label>
            <label>เลขที่ใบส่งของ/ใบกำกับภาษี/ใบเสร็จ<input name="receipt_no" value="<?= $f('receipt_no') ?>" maxlength="50"></label>
            <label>วันที่ใบส่งของ/ใบเสร็จ<input type="date" name="invoice_date" value="<?= $f('invoice_date') ?>"></label>
            <label data-show-when="type=repair,credit">วันที่ตรวจรับพัสดุ<input type="date" name="inspect_date" value="<?= $f('inspect_date') ?>"></label>
        </div>
        <div class="form-actions">
            <button class="btn btn-primary" type="submit" name="save_as" value="submit"><?= icon('check') ?> บันทึก</button>
            <button class="btn" type="submit" name="save_as" value="draft">บันทึกเป็นร่าง</button>
            <a class="btn" href="<?= e($id ? url('procurement_form.php', ['view' => $id]) : url('procurement.php')) ?>">ยกเลิก</a>
        </div>
    </div>
</form>
<?php page_footer();
