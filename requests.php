<?php
require __DIR__ . '/inc/bootstrap.php';
require_login();
$pdo = db();
$canManage = can_update_requests();

$units = [];
try {
    $units = $pdo->query('SELECT id, type_volume FROM type_volume ORDER BY type_volume')->fetchAll(PDO::FETCH_KEY_PAIR);
} catch (Throwable $e) { /* ไม่มีตารางหน่วยนับ */ }

// ---------- บันทึกคำขอใหม่ / แก้ไข ----------
$errors = [];
$form = ['id' => null, 'request_type' => get('new') === 'purchase' ? 'purchase' : 'repair', 'asset_id' => int_or_null(get('asset_id')),
    'asset_name' => '', 'asset_description' => '', 'details' => '', 'details_buy' => '', 'asset_volume' => '', 'type_asset' => null];

if (get('edit')) {
    $st = $pdo->prepare('SELECT * FROM service_requests WHERE id = ?');
    $st->execute([(int) get('edit')]);
    $row = $st->fetch();
    if ($row && ((int) $row['user_id'] === uid() || has_role('admin')) && $row['status'] === 'pending') {
        $form = array_merge($form, $row);
    } else {
        flash('error', 'แก้ไขได้เฉพาะคำขอของคุณที่ยังรอตรวจสอบ');
        redirect('requests.php');
    }
}
if ($form['asset_id'] && !$form['asset_name']) {
    $st = $pdo->prepare('SELECT asset_code, name FROM assets WHERE id = ?');
    $st->execute([$form['asset_id']]);
    if ($a = $st->fetch()) $form['asset_name'] = $a['name'];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && post('action') === 'save') {
    $form['id'] = int_or_null(post('id'));
    $form['request_type'] = post('request_type') === 'purchase' ? 'purchase' : 'repair';
    $form['asset_id'] = int_or_null(post('asset_id'));
    $form['asset_name'] = mb_substr(post('asset_name'), 0, 255);
    $form['asset_description'] = mb_substr(post('asset_description'), 0, 2000);
    $form['details'] = mb_substr(post('details'), 0, 5000);
    $form['details_buy'] = mb_substr(post('details_buy'), 0, 5000);
    $form['asset_volume'] = int_or_null(post('asset_volume'));
    $form['type_asset'] = int_or_null(post('type_asset'));

    if ($form['request_type'] === 'repair') {
        if ($form['asset_id'] && !can_view_asset($form['asset_id'])) $errors[] = 'คุณไม่มีสิทธิ์แจ้งซ่อมครุภัณฑ์รายการนี้';
        $form['details_buy'] = null;
        $form['asset_volume'] = null;
        $form['type_asset'] = null;
    } else {
        $form['asset_id'] = null;
        if (!$form['asset_volume'] || $form['asset_volume'] < 1) $errors[] = 'กรุณาระบุจำนวนที่ต้องการ';
    }
    if ($form['asset_name'] === '') $errors[] = $form['request_type'] === 'repair' ? 'กรุณาระบุครุภัณฑ์ที่ต้องการซ่อม' : 'กรุณาระบุรายการที่ต้องการซื้อ';
    if ($form['details'] === '') $errors[] = $form['request_type'] === 'repair' ? 'กรุณาระบุอาการชำรุด' : 'กรุณาระบุเหตุผลความจำเป็น';

    if (!$errors) {
        $vals = [$form['request_type'], $form['asset_id'], $form['asset_name'], $form['asset_description'] ?: null, $form['details'],
            $form['details_buy'] ?: null, $form['asset_volume'], $form['type_asset']];
        if ($form['id']) {
            $st = $pdo->prepare('SELECT user_id, status FROM service_requests WHERE id = ?');
            $st->execute([$form['id']]);
            $old = $st->fetch();
            if (!$old || ($old['user_id'] != uid() && !has_role('admin')) || $old['status'] !== 'pending') {
                flash('error', 'แก้ไขคำขอนี้ไม่ได้');
                redirect('requests.php');
            }
            $pdo->prepare('UPDATE service_requests SET request_type=?, asset_id=?, asset_name=?, asset_description=?, details=?, details_buy=?, asset_volume=?, type_asset=? WHERE id=?')
                ->execute(array_merge($vals, [$form['id']]));
            log_activity(uid(), 'request_update', "แก้ไขคำขอ #{$form['id']}");
            flash('success', 'บันทึกการแก้ไขเรียบร้อย');
            redirect('request_view.php', ['id' => $form['id']]);
        }
        $pdo->prepare("INSERT INTO service_requests (user_id, request_type, asset_id, asset_name, asset_description, details, details_buy, asset_volume, type_asset, status)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'pending')")->execute(array_merge([uid()], $vals));
        $newId = (int) $pdo->lastInsertId();
        $typeTh = $form['request_type'] === 'repair' ? 'แจ้งซ่อม' : 'ขอซื้อ';
        $me = current_user();
        log_activity(uid(), 'request_create', "$typeTh #$newId: {$form['asset_name']}");
        notify_officers("มีคำขอ{$typeTh}ใหม่", "{$me['full_name']} {$typeTh}: {$form['asset_name']}", 'request_view.php?id=' . $newId, 'warning');
        telegram_notify_admins("<b>" . ($form['request_type'] === 'repair' ? '🛠 แจ้งซ่อมใหม่' : '🛒 ขอซื้อใหม่') . " #$newId</b>\nรายการ: <b>" . tg($form['asset_name']) . "</b>\nผู้แจ้ง: " . tg($me['full_name']) . "\nรายละเอียด: " . tg(mb_substr($form['details'], 0, 300)));
        flash('success', "ส่งคำขอ{$typeTh}เรียบร้อย (เลขที่ #$newId) — ดาวน์โหลดบันทึกข้อความได้ที่หน้ารายละเอียด");
        redirect('request_view.php', ['id' => $newId]);
    }
}

// ---------- รายการ ----------
$tab = ($canManage && get('tab') === 'manage') ? 'manage' : 'mine';
$status = get('status');
$type = get('type');
$q = mb_substr(get('q'), 0, 100);
$where = [];
$params = [];
if ($tab === 'mine') { $where[] = 'r.user_id = ?'; $params[] = uid(); }
if (isset(request_statuses()[$status])) { $where[] = 'r.status = ?'; $params[] = $status; }
if (in_array($type, ['repair', 'purchase'], true)) { $where[] = 'r.request_type = ?'; $params[] = $type; }
if ($q !== '') { $where[] = '(r.asset_name LIKE ? OR u.full_name LIKE ? OR r.id = ?)'; array_push($params, "%$q%", "%$q%", (int) ltrim($q, '#')); }
$whereSql = $where ? implode(' AND ', $where) : '1=1';

$st = $pdo->prepare("SELECT COUNT(*) FROM service_requests r LEFT JOIN users u ON u.id = r.user_id WHERE $whereSql");
$st->execute($params);
$total = (int) $st->fetchColumn();
list($offset, $limit, $page, $pages) = paginate($total, 20);
$st = $pdo->prepare("SELECT r.*, u.full_name, u.department, a.asset_code FROM service_requests r
    LEFT JOIN users u ON u.id = r.user_id LEFT JOIN assets a ON a.id = r.asset_id
    WHERE $whereSql ORDER BY CASE r.status WHEN 'pending' THEN 1 WHEN 'in_progress' THEN 2 WHEN 'approved' THEN 3 WHEN 'completed' THEN 4 ELSE 5 END, r.created_at DESC LIMIT $limit OFFSET $offset");
$st->execute($params);
$rows = $st->fetchAll();

$pendingCount = $canManage ? (int) $pdo->query("SELECT COUNT(*) FROM service_requests WHERE status = 'pending'")->fetchColumn() : 0;
$showForm = get('new') || get('edit') || $errors;

page_header('แจ้งซ่อม / ขอซื้อ', 'requests');
?>
<?php if ($errors): ?><div class="flash flash-error"><?= icon('alert') ?><span><?= implode('<br>', array_map('e', $errors)) ?></span></div><?php endif; ?>

<?php if ($showForm): ?>
<form class="card" method="post">
    <?= card_head($form['id'] ? 'แก้ไขคำขอ #' . (int) $form['id'] : 'สร้างคำขอใหม่') ?>
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="save">
    <?php if ($form['id']): ?><input type="hidden" name="id" value="<?= (int) $form['id'] ?>"><?php endif; ?>

    <div class="btn-row" style="margin-bottom:14px">
        <label class="check"><input type="radio" name="request_type" value="repair" <?= $form['request_type'] === 'repair' ? 'checked' : '' ?>> <?= icon('wrench') ?> แจ้งซ่อมครุภัณฑ์</label>
        <label class="check" style="margin-left:18px"><input type="radio" name="request_type" value="purchase" <?= $form['request_type'] === 'purchase' ? 'checked' : '' ?>> <?= icon('cart') ?> ขอซื้อวัสดุ/ครุภัณฑ์</label>
    </div>

    <div class="form-grid">
        <div class="full ac-wrap ac-scope" data-show-when="request_type=repair">
            <label>ค้นหาครุภัณฑ์ที่ชำรุด (พิมพ์รหัสหรือชื่อ อย่างน้อย 2 ตัวอักษร)
                <input type="search" data-asset-search data-api="<?= e(url('api.php', ['action' => 'asset_search'])) ?>" placeholder="เช่น 7440 หรือ คอมพิวเตอร์" autocomplete="off">
            </label>
            <input type="hidden" name="asset_id" value="<?= e($form['asset_id']) ?>" data-asset-id>
            <span class="hint">หรือพิมพ์ชื่อครุภัณฑ์เองในช่องด้านล่าง ถ้าหาไม่พบ</span>
            <label style="margin-top:10px">ชื่อครุภัณฑ์ <span class="req">*</span>
                <input name="asset_name" value="<?= e($form['asset_name']) ?>" maxlength="255" data-asset-name required>
            </label>
        </div>
        <label class="full" data-show-when="request_type=purchase">รายการที่ต้องการซื้อ <span class="req">*</span>
            <input name="asset_name" value="<?= e($form['asset_name']) ?>" maxlength="255" data-req>
        </label>
        <label class="full">รายละเอียด / สเปก (ถ้ามี)
            <input name="asset_description" value="<?= e($form['asset_description']) ?>" maxlength="2000">
        </label>
        <label class="full"><span data-show-when="request_type=repair">อาการชำรุด <span class="req">*</span></span><span data-show-when="request_type=purchase">เหตุผลความจำเป็น <span class="req">*</span></span>
            <textarea name="details" rows="3" required><?= e($form['details']) ?></textarea>
        </label>
        <div class="full form-grid cols-3" data-show-when="request_type=purchase">
            <label>จำนวน <span class="req">*</span><input type="number" min="1" name="asset_volume" value="<?= e($form['asset_volume']) ?>" data-req></label>
            <label>หน่วยนับ<select name="type_asset"><?= options($units, $form['type_asset'], '— เลือก —') ?></select></label>
            <label>รายละเอียดเพิ่มเติม<input name="details_buy" value="<?= e($form['details_buy']) ?>" maxlength="5000"></label>
        </div>
    </div>
    <div class="form-actions">
        <button class="btn btn-primary" type="submit"><?= icon('send') ?> <?= $form['id'] ? 'บันทึก' : 'ส่งคำขอ' ?></button>
        <a class="btn" href="<?= e(url('requests.php')) ?>">ยกเลิก</a>
    </div>
</form>
<?php endif; ?>

<div class="tabs" <?= $showForm ? 'style="margin-top:16px"' : '' ?>>
    <a class="<?= $tab === 'mine' ? 'active' : '' ?>" href="<?= e(url('requests.php')) ?>"><?= icon('user') ?> คำขอของฉัน</a>
    <?php if ($canManage): ?>
        <a class="<?= $tab === 'manage' ? 'active' : '' ?>" href="<?= e(url('requests.php', ['tab' => 'manage'])) ?>"><?= icon('list') ?> จัดการคำขอทั้งหมด <?php if ($pendingCount): ?><span class="count"><?= $pendingCount ?></span><?php endif; ?></a>
    <?php endif; ?>
    <span class="spacer"></span>
    <?php if (!$showForm): ?>
        <a class="btn btn-primary btn-sm" style="margin-bottom:6px" href="<?= e(url('requests.php', ['new' => 'repair'])) ?>"><?= icon('plus') ?> สร้างคำขอใหม่</a>
    <?php endif; ?>
</div>

<div class="card">
    <form class="toolbar" method="get">
        <input type="hidden" name="tab" value="<?= e($tab) ?>">
        <label class="grow">ค้นหา <input type="search" name="q" value="<?= e($q) ?>" placeholder="เลขที่, รายการ<?= $tab === 'manage' ? ', ชื่อผู้แจ้ง' : '' ?>"></label>
        <label>ประเภท <select name="type" data-autosubmit><?= options(['repair' => 'แจ้งซ่อม', 'purchase' => 'ขอซื้อ'], $type, 'ทั้งหมด') ?></select></label>
        <label>สถานะ <select name="status" data-autosubmit><?= options(array_map(function ($s) { return $s[0]; }, request_statuses()), $status, 'ทั้งหมด') ?></select></label>
        <button class="btn btn-primary" type="submit"><?= icon('search') ?></button>
    </form>
    <div class="table-wrap">
        <table>
            <thead><tr><th>เลขที่</th><th>ประเภท</th><th>รายการ</th><?php if ($tab === 'manage'): ?><th class="hide-sm">ผู้แจ้ง</th><?php endif; ?><th>วันที่แจ้ง</th><th>สถานะ</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($rows as $r): ?>
                <tr>
                    <td class="code">#<?= (int) $r['id'] ?></td>
                    <td><?= $r['request_type'] === 'repair' ? badge('แจ้งซ่อม', 'b-warn') : badge('ขอซื้อ', 'b-info') ?></td>
                    <td><?= e($r['asset_name']) ?><?php if ($r['asset_code']): ?><span class="sub"><?= e($r['asset_code']) ?></span><?php endif; ?></td>
                    <?php if ($tab === 'manage'): ?><td class="hide-sm"><?= e($r['full_name']) ?><span class="sub"><?= e($r['department']) ?></span></td><?php endif; ?>
                    <td><?= e(thai_date($r['created_at'])) ?></td>
                    <td><?= status_badge(request_statuses(), $r['status']) ?></td>
                    <td class="actions"><a class="btn btn-sm" href="<?= e(url('request_view.php', ['id' => $r['id']])) ?>"><?= icon('eye') ?> ดู</a></td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$rows): ?><tr><td colspan="7" class="empty">ยังไม่มีคำขอ</td></tr><?php endif; ?>
            </tbody>
        </table>
    </div>
    <?= pager_html($page, $pages, $total) ?>
</div>
<?php page_footer();
