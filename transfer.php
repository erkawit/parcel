<?php
require __DIR__ . '/inc/bootstrap.php';
require_login();
$pdo = db();
$me = current_user();
$officer = is_officer();

function load_transfer($id)
{
    $st = db()->prepare('SELECT t.*, a.name AS asset_name, a.asset_code FROM transfer_requests t JOIN assets a ON a.id = t.asset_id WHERE t.id = ?');
    $st->execute([(int) $id]);
    return $st->fetch();
}

function can_decide_transfer(array $t)
{
    if ($t['status'] !== 'pending') return false;
    if (is_officer()) return true;
    return $t['transfer_type'] === 'user' && (int) $t['to_user_id'] === uid();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = post('action');

    if ($action === 'create') {
        $assetId = (int) post('asset_id');
        $type = post('transfer_type');
        $toUser = int_or_null(post('to_user_id'));
        $newLoc = mb_substr(post('new_location'), 0, 200);
        $reason = mb_substr(post('reason'), 0, 2000);

        $st = $pdo->prepare('SELECT id, name, holder_id FROM assets WHERE id = ?');
        $st->execute([$assetId]);
        $asset = $st->fetch();
        $err = null;
        if (!$asset) $err = 'กรุณาเลือกครุภัณฑ์';
        elseif (!$officer && (int) $asset['holder_id'] !== uid()) $err = 'โอนได้เฉพาะครุภัณฑ์ที่คุณถือครองอยู่';
        elseif (!isset(transfer_types()[$type])) $err = 'กรุณาเลือกประเภทการโอน';
        elseif ($type === 'user' && !$toUser) $err = 'กรุณาเลือกผู้รับโอน';
        elseif ($type === 'user' && $toUser === (int) $asset['holder_id']) $err = 'ผู้รับโอนเป็นผู้ถือครองอยู่แล้ว';
        if (!$err && $type === 'user') {
            $c = $pdo->prepare('SELECT COUNT(*) FROM users WHERE id = ? AND status = 1');
            $c->execute([$toUser]);
            if (!$c->fetchColumn()) $err = 'ไม่พบผู้รับโอน';
        }
        if (!$err) {
            $c = $pdo->prepare("SELECT COUNT(*) FROM transfer_requests WHERE asset_id = ? AND status = 'pending'");
            $c->execute([$assetId]);
            if ($c->fetchColumn()) $err = 'ครุภัณฑ์นี้มีคำขอโอนที่รออนุมัติอยู่แล้ว';
        }
        if ($err) {
            flash('error', $err);
            redirect('transfer.php', ['new' => 1, 'asset_id' => $assetId ?: null]);
        }
        if ($type !== 'user') $toUser = null;
        if ($type === 'supply' && $newLoc !== '') {
            $reason = 'โอนไปที่ตั้ง: ' . $newLoc . ($reason !== '' ? "\n" . $reason : '');
        }
        $fromUser = (int) ($asset['holder_id'] ?: uid());
        $pdo->prepare('INSERT INTO transfer_requests (asset_id, from_user_id, to_user_id, transfer_type, reason) VALUES (?, ?, ?, ?, ?)')
            ->execute([$assetId, $fromUser, $toUser, $type, $reason ?: null]);
        $tid = (int) $pdo->lastInsertId();
        log_activity(uid(), 'transfer_request', "ขอโอนย้าย {$asset['name']} (" . transfer_types()[$type] . ')');

        $msg = "{$me['full_name']} ขอโอน \"{$asset['name']}\" — " . transfer_types()[$type] . ($newLoc ? " ไปที่ $newLoc" : '');
        notify_officers('คำขอโอนย้ายครุภัณฑ์', $msg, 'transfer.php?tab=approve');
        if ($toUser) {
            notify($toUser, 'มีครุภัณฑ์โอนมาให้คุณ', "{$me['full_name']} ต้องการโอน \"{$asset['name']}\" ให้คุณ กรุณาตรวจสอบของจริงก่อนกดรับ", 'transfer.php?tab=incoming');
            telegram_notify_user($toUser, 'transfer', "<b>📦 มีครุภัณฑ์โอนมาให้ท่าน</b>\nผู้โอน: " . tg($me['full_name']) . "\nรายการ: <b>" . tg($asset['name']) . "</b>\n⚠️ กรุณาตรวจสอบของจริงก่อนกดรับในเมนู โอนย้ายครุภัณฑ์");
        }
        flash('success', $toUser ? 'ส่งคำขอแล้ว รอผู้รับกดยืนยันการรับ' : 'ส่งคำขอแล้ว รอเจ้าหน้าที่พัสดุอนุมัติ');
        redirect('transfer.php');
    }

    if (in_array($action, ['approve', 'reject', 'cancel'], true)) {
        $t = load_transfer(post('id'));
        if (!$t) {
            flash('error', 'ไม่พบคำขอ');
            redirect('transfer.php');
        }
        if ($action === 'cancel') {
            if ($t['status'] !== 'pending' || ((int) $t['from_user_id'] !== uid() && !$officer)) {
                flash('error', 'ยกเลิกคำขอนี้ไม่ได้');
            } else {
                $pdo->prepare("DELETE FROM transfer_requests WHERE id = ? AND status = 'pending'")->execute([$t['id']]);
                log_activity(uid(), 'transfer_cancel', "ยกเลิกคำขอโอน {$t['asset_name']}");
                flash('success', 'ยกเลิกคำขอแล้ว');
            }
            redirect('transfer.php');
        }
        if (!can_decide_transfer($t)) {
            flash('error', 'คุณไม่มีสิทธิ์อนุมัติคำขอนี้ หรือคำขอถูกดำเนินการไปแล้ว');
            redirect('transfer.php');
        }
        if ($action === 'approve') {
            $pdo->beginTransaction();
            $pdo->prepare("UPDATE transfer_requests SET status = 'approved', approved_by = ?, approved_at = NOW() WHERE id = ? AND status = 'pending'")->execute([uid(), $t['id']]);
            if ($t['transfer_type'] === 'user' && $t['to_user_id']) {
                $pdo->prepare('UPDATE assets SET holder_id = ? WHERE id = ?')->execute([$t['to_user_id'], $t['asset_id']]);
            } else {
                $pdo->prepare('UPDATE assets SET holder_id = NULL WHERE id = ?')->execute([$t['asset_id']]);
                if ($t['transfer_type'] === 'supply' && preg_match('/โอนไปที่ตั้ง:\s*(.+?)(?:\n|$)/u', (string) $t['reason'], $m)) {
                    $pdo->prepare('UPDATE assets SET location = ? WHERE id = ?')->execute([trim($m[1]), $t['asset_id']]);
                }
            }
            $pdo->commit();
            log_activity(uid(), 'transfer_approve', "อนุมัติโอนย้าย {$t['asset_code']} {$t['asset_name']}");
            notify($t['from_user_id'], 'คำขอโอนย้ายได้รับอนุมัติ', "\"{$t['asset_name']}\" โอนเรียบร้อยแล้ว", 'transfer.php', 'success');
            telegram_notify_user($t['from_user_id'], 'transfer', "<b>✅ คำขอโอนย้ายได้รับอนุมัติ</b>\nรายการ: <b>" . tg($t['asset_name']) . "</b>");
            flash('success', 'อนุมัติแล้ว ระบบปรับผู้ถือครองให้อัตโนมัติ');
        } else {
            $note = mb_substr(post('notes'), 0, 1000);
            $pdo->prepare("UPDATE transfer_requests SET status = 'rejected', approved_by = ?, approved_at = NOW(), notes = ? WHERE id = ? AND status = 'pending'")
                ->execute([uid(), $note ?: null, $t['id']]);
            log_activity(uid(), 'transfer_reject', "ไม่อนุมัติโอนย้าย {$t['asset_code']} {$t['asset_name']}");
            notify($t['from_user_id'], 'คำขอโอนย้ายไม่ได้รับอนุมัติ', "\"{$t['asset_name']}\"" . ($note ? " เหตุผล: $note" : ''), 'transfer.php', 'danger');
            telegram_notify_user($t['from_user_id'], 'transfer', "<b>❌ คำขอโอนย้ายไม่ได้รับอนุมัติ</b>\nรายการ: <b>" . tg($t['asset_name']) . "</b>" . ($note ? "\nเหตุผล: " . tg($note) : ''));
            flash('success', 'บันทึกการไม่อนุมัติแล้ว');
        }
        redirect('transfer.php', ['tab' => post('tab') ?: null]);
    }
}

// ---------- ข้อมูลสำหรับแสดงผล ----------
$incoming = $pdo->prepare("SELECT t.*, a.name AS asset_name, a.asset_code, f.full_name AS from_name FROM transfer_requests t
    JOIN assets a ON a.id = t.asset_id JOIN users f ON f.id = t.from_user_id
    WHERE t.status = 'pending' AND t.transfer_type = 'user' AND t.to_user_id = ? ORDER BY t.created_at");
$incoming->execute([uid()]);
$incoming = $incoming->fetchAll();

$approveList = [];
if ($officer) {
    $approveList = $pdo->query("SELECT t.*, a.name AS asset_name, a.asset_code, f.full_name AS from_name, tu.full_name AS to_name FROM transfer_requests t
        JOIN assets a ON a.id = t.asset_id JOIN users f ON f.id = t.from_user_id LEFT JOIN users tu ON tu.id = t.to_user_id
        WHERE t.status = 'pending' ORDER BY t.created_at")->fetchAll();
}

$tabs = ['mine' => 'คำขอของฉัน', 'incoming' => 'รอฉันกดรับ'];
if ($officer) $tabs['approve'] = 'รออนุมัติ (พัสดุ)';
if ($officer) $tabs['history'] = 'ประวัติทั้งหมด';
$tab = isset($tabs[get('tab')]) ? get('tab') : ($incoming ? 'incoming' : 'mine');
if (get('new')) $tab = 'mine';

if ($tab === 'mine' || $tab === 'history') {
    $w = $tab === 'mine' ? 't.from_user_id = ?' : '1=1';
    $p = $tab === 'mine' ? [uid()] : [];
    $st = $pdo->prepare("SELECT COUNT(*) FROM transfer_requests t WHERE $w");
    $st->execute($p);
    $total = (int) $st->fetchColumn();
    list($offset, $limit, $page, $pages) = paginate($total, 20);
    $st = $pdo->prepare("SELECT t.*, a.name AS asset_name, a.asset_code, f.full_name AS from_name, tu.full_name AS to_name FROM transfer_requests t
        JOIN assets a ON a.id = t.asset_id LEFT JOIN users f ON f.id = t.from_user_id LEFT JOIN users tu ON tu.id = t.to_user_id
        WHERE $w ORDER BY t.created_at DESC LIMIT $limit OFFSET $offset");
    $st->execute($p);
    $list = $st->fetchAll();
}

$showForm = (bool) get('new');
if ($showForm) {
    $preAsset = int_or_null(get('asset_id'));
    $myAssets = $pdo->prepare("SELECT a.id, CONCAT(a.asset_code, '  ', a.name) FROM assets a
        WHERE a.holder_id = ? AND NOT EXISTS (SELECT 1 FROM transfer_requests t WHERE t.asset_id = a.id AND t.status = 'pending') ORDER BY a.asset_code");
    $myAssets->execute([uid()]);
    $myAssets = $myAssets->fetchAll(PDO::FETCH_KEY_PAIR);
    $preLabel = '';
    if ($preAsset && !isset($myAssets[$preAsset]) && $officer) {
        $s = $pdo->prepare("SELECT CONCAT(asset_code, ' ', name) FROM assets WHERE id = ?");
        $s->execute([$preAsset]);
        $preLabel = (string) $s->fetchColumn();
    }
    $users = $pdo->prepare("SELECT id, CONCAT(full_name, CASE WHEN department IS NULL OR department = '' THEN '' ELSE CONCAT(' (', department, ')') END) FROM users WHERE status = 1 AND id <> ? ORDER BY full_name");
    $users->execute([uid()]);
    $users = $users->fetchAll(PDO::FETCH_KEY_PAIR);
    $locs = $pdo->query("SELECT DISTINCT location FROM assets WHERE location IS NOT NULL AND location <> '' ORDER BY location")->fetchAll(PDO::FETCH_COLUMN);
}

function transfer_dest(array $t)
{
    if ($t['transfer_type'] === 'user') return $t['to_name'] ?? '-';
    if ($t['transfer_type'] === 'supply' && preg_match('/โอนไปที่ตั้ง:\s*(.+?)(?:\n|$)/u', (string) $t['reason'], $m)) return 'ที่ตั้ง: ' . trim($m[1]);
    return transfer_types()[$t['transfer_type']] ?? '-';
}

page_header('โอนย้ายครุภัณฑ์', 'transfer');
?>

<?php if ($showForm): ?>
<form class="card" method="post">
    <?= card_head('ขอโอนย้ายครุภัณฑ์') ?>
    <?= csrf_field() ?><input type="hidden" name="action" value="create">
    <div class="form-grid">
        <?php if ($officer): ?>
            <div class="full ac-wrap ac-scope">
                <label>ครุภัณฑ์ <span class="req">*</span> <span class="hint" style="display:inline">(เจ้าหน้าที่พัสดุเลือกได้ทุกรายการ)</span>
                    <input type="search" data-asset-search data-api="<?= e(url('api.php', ['action' => 'asset_search'])) ?>" value="<?= e($preLabel ?: ($myAssets[$preAsset] ?? '')) ?>" placeholder="พิมพ์รหัสหรือชื่อครุภัณฑ์" autocomplete="off" required>
                </label>
                <input type="hidden" name="asset_id" value="<?= e($preAsset) ?>" data-asset-id>
            </div>
        <?php else: ?>
            <label class="full">ครุภัณฑ์ของฉัน <span class="req">*</span>
                <select name="asset_id" required><?= options($myAssets, $preAsset, $myAssets ? '— เลือกครุภัณฑ์ —' : 'ไม่มีครุภัณฑ์ที่โอนได้') ?></select>
            </label>
        <?php endif; ?>
        <div class="full">
            <label>ประเภทการโอน <span class="req">*</span></label>
            <div class="btn-row" style="margin-top:6px">
                <?php foreach (transfer_types() as $k => $label): ?>
                    <label class="check" style="margin-right:16px"><input type="radio" name="transfer_type" value="<?= e($k) ?>" <?= $k === 'user' ? 'checked' : '' ?>> <?= e($label) ?></label>
                <?php endforeach; ?>
            </div>
        </div>
        <label class="full" data-show-when="transfer_type=user">โอนให้ <span class="req">*</span>
            <select name="to_user_id" data-req><?= options($users, null, '— เลือกผู้รับ —') ?></select>
        </label>
        <label class="full" data-show-when="transfer_type=supply">ย้ายไปที่ตั้งใหม่ (ไม่บังคับ)
            <input name="new_location" list="loc-list" maxlength="200" placeholder="เว้นว่าง = คืนงานพัสดุ">
            <datalist id="loc-list"><?php foreach ($locs as $l): ?><option value="<?= e($l) ?>"><?php endforeach; ?></datalist>
        </label>
        <label class="full">เหตุผล / หมายเหตุ <textarea name="reason" rows="2" maxlength="2000"></textarea></label>
    </div>
    <div class="note" style="margin-top:12px">โอนให้ผู้ใช้อื่น: ผู้รับต้องกดยืนยันรับในระบบ · คืนพัสดุ/ส่งซ่อม: เจ้าหน้าที่พัสดุเป็นผู้อนุมัติ</div>
    <div class="form-actions">
        <button class="btn btn-primary" type="submit"><?= icon('send') ?> ส่งคำขอ</button>
        <a class="btn" href="<?= e(url('transfer.php')) ?>">ยกเลิก</a>
    </div>
</form>
<?php endif; ?>

<div class="tabs" <?= $showForm ? 'style="margin-top:16px"' : '' ?>>
    <?php foreach ($tabs as $k => $label):
        $cnt = $k === 'incoming' ? count($incoming) : ($k === 'approve' ? count($approveList) : 0); ?>
        <a class="<?= $tab === $k ? 'active' : '' ?>" href="<?= e(url('transfer.php', ['tab' => $k])) ?>"><?= e($label) ?><?php if ($cnt): ?> <span class="count"><?= $cnt ?></span><?php endif; ?></a>
    <?php endforeach; ?>
    <span class="spacer"></span>
    <?php if (!$showForm): ?><a class="btn btn-primary btn-sm" style="margin-bottom:6px" href="<?= e(url('transfer.php', ['new' => 1])) ?>"><?= icon('plus') ?> ขอโอนย้าย</a><?php endif; ?>
</div>

<div class="card">
<?php if ($tab === 'incoming' || $tab === 'approve'):
    $items = $tab === 'incoming' ? $incoming : $approveList; ?>
    <?php if ($tab === 'incoming'): ?><div class="note warn" style="margin-bottom:12px">กรุณาตรวจสอบครุภัณฑ์จริงให้เรียบร้อยก่อนกด "รับ" — เมื่อรับแล้วครุภัณฑ์จะอยู่ในความรับผิดชอบของคุณ</div><?php endif; ?>
    <div class="table-wrap"><table>
        <thead><tr><th>วันที่ขอ</th><th>ครุภัณฑ์</th><th>ผู้ขอ</th><th>ประเภท / ปลายทาง</th><th>เหตุผล</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($items as $t): ?>
            <tr>
                <td><?= e(thai_date($t['created_at'])) ?></td>
                <td><b><?= e($t['asset_code']) ?></b><span class="sub"><?= e($t['asset_name']) ?></span></td>
                <td><?= e($t['from_name']) ?></td>
                <td><?= e(transfer_types()[$t['transfer_type']] ?? '') ?><span class="sub"><?= e(transfer_dest($t)) ?></span></td>
                <td class="small"><?= nl2br(e($t['reason'])) ?></td>
                <td class="actions">
                    <form method="post" data-confirm="<?= $tab === 'incoming' ? 'ยืนยันรับครุภัณฑ์ ' . e($t['asset_code']) . ' เข้าความรับผิดชอบของคุณ?' : 'อนุมัติการโอน ' . e($t['asset_code']) . '?' ?>">
                        <?= csrf_field() ?><input type="hidden" name="action" value="approve"><input type="hidden" name="id" value="<?= (int) $t['id'] ?>"><input type="hidden" name="tab" value="<?= e($tab) ?>">
                        <button class="btn btn-sm btn-ok" type="submit"><?= icon('check') ?> <?= $tab === 'incoming' ? 'รับ' : 'อนุมัติ' ?></button>
                    </form>
                    <button class="btn btn-sm btn-danger" type="button" data-open="dlg-reject" data-fill='<?= e(json_encode(['id' => (int) $t['id'], 'tab' => $tab])) ?>'><?= icon('x') ?> ไม่<?= $tab === 'incoming' ? 'รับ' : 'อนุมัติ' ?></button>
                </td>
            </tr>
        <?php endforeach; ?>
        <?php if (!$items): ?><tr><td colspan="6" class="empty">ไม่มีรายการรอดำเนินการ</td></tr><?php endif; ?>
        </tbody>
    </table></div>
<?php else: ?>
    <div class="table-wrap"><table>
        <thead><tr><th>วันที่ขอ</th><th>ครุภัณฑ์</th><?php if ($tab === 'history'): ?><th>ผู้ขอ</th><?php endif; ?><th>ประเภท / ปลายทาง</th><th>สถานะ</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($list as $t): ?>
            <tr>
                <td><?= e(thai_date($t['created_at'])) ?></td>
                <td><b><?= e($t['asset_code']) ?></b><span class="sub"><?= e($t['asset_name']) ?></span></td>
                <?php if ($tab === 'history'): ?><td><?= e($t['from_name']) ?></td><?php endif; ?>
                <td><?= e(transfer_types()[$t['transfer_type']] ?? '') ?><span class="sub"><?= e(transfer_dest($t)) ?></span></td>
                <td><?= status_badge(transfer_statuses(), $t['status']) ?><?php if ($t['notes']): ?><span class="sub"><?= e($t['notes']) ?></span><?php endif; ?></td>
                <td class="actions">
                    <?php if ($t['status'] === 'pending' && ((int) $t['from_user_id'] === uid() || $officer)): ?>
                    <form method="post" data-confirm="ยกเลิกคำขอโอน <?= e($t['asset_code']) ?>?" data-danger>
                        <?= csrf_field() ?><input type="hidden" name="action" value="cancel"><input type="hidden" name="id" value="<?= (int) $t['id'] ?>">
                        <button class="btn btn-sm btn-danger" type="submit">ยกเลิกคำขอ</button>
                    </form>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        <?php if (!$list): ?><tr><td colspan="6" class="empty">ยังไม่มีคำขอโอนย้าย</td></tr><?php endif; ?>
        </tbody>
    </table></div>
    <?= pager_html($page, $pages, $total) ?>
<?php endif; ?>
</div>

<dialog class="modal" id="dlg-reject">
    <form method="post">
        <div class="modal-head"><h3>ไม่อนุมัติ / ไม่รับ</h3><button class="modal-x" type="button" data-close>×</button></div>
        <div class="modal-body">
            <?= csrf_field() ?><input type="hidden" name="action" value="reject"><input type="hidden" name="id"><input type="hidden" name="tab">
            <label>เหตุผล (ผู้ขอจะเห็นข้อความนี้) <textarea name="notes" rows="3" maxlength="1000" required></textarea></label>
        </div>
        <div class="modal-foot"><button class="btn" type="button" data-close>ยกเลิก</button><button class="btn btn-danger" type="submit">บันทึก</button></div>
    </form>
</dialog>
<?php page_footer();
