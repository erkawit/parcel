<?php
require __DIR__ . '/inc/bootstrap.php';
require_login();
$pdo = db();

$q = mb_substr(get('q'), 0, 100);
$where = 'a.holder_id = ?';
$params = [uid()];
if ($q !== '') {
    $where .= ' AND (a.asset_code LIKE ? OR a.name LIKE ? OR a.serial_number LIKE ?)';
    array_push($params, "%$q%", "%$q%", "%$q%");
}
$st = $pdo->prepare("SELECT COUNT(*) FROM assets a WHERE $where");
$st->execute($params);
$total = (int) $st->fetchColumn();
list($offset, $limit, $page, $pages) = paginate($total, 25);

$st = $pdo->prepare("SELECT a.*, c.name AS category_name,
        (SELECT COUNT(*) FROM transfer_requests t WHERE t.asset_id = a.id AND t.status = 'pending') AS pending_transfer,
        (SELECT COUNT(*) FROM service_requests r WHERE r.asset_id = a.id AND r.status IN ('pending','in_progress','approved')) AS open_request
    FROM assets a LEFT JOIN asset_categories c ON c.id = a.category_id
    WHERE $where ORDER BY a.asset_code LIMIT $limit OFFSET $offset");
$st->execute($params);
$rows = $st->fetchAll();

$sum = $pdo->prepare('SELECT COALESCE(SUM(purchase_price),0) FROM assets WHERE holder_id = ?');
$sum->execute([uid()]);

page_header('ครุภัณฑ์ของฉัน', 'my_assets');
?>
<div class="grid-4">
    <div class="stat"><small>ครุภัณฑ์ที่ถือครอง</small><b><?= number_format($total) ?></b></div>
    <div class="stat gold"><small>มูลค่ารวม (บาท)</small><b><?= number_format((float) $sum->fetchColumn()) ?></b></div>
    <a class="stat ok" href="<?= e(url('requests.php', ['new' => 'repair'])) ?>"><small>ของชำรุด?</small><b style="font-size:18px;margin-top:10px">+ แจ้งซ่อม</b></a>
    <a class="stat" href="<?= e(url('transfer.php', ['new' => 1])) ?>"><small>ส่งต่อ / คืนพัสดุ</small><b style="font-size:18px;margin-top:10px">+ ขอโอนย้าย</b></a>
</div>

<div class="card" style="margin-top:16px">
    <form class="toolbar" method="get">
        <label class="grow">ค้นหา <input type="search" name="q" value="<?= e($q) ?>" placeholder="รหัส, ชื่อ, Serial"></label>
        <button class="btn btn-primary" type="submit"><?= icon('search') ?> ค้นหา</button>
    </form>
    <div class="table-wrap">
        <table>
            <thead><tr><th></th><th>รหัสครุภัณฑ์</th><th>ชื่อครุภัณฑ์</th><th class="hide-sm">หมวดหมู่</th><th class="hide-sm">ที่ตั้ง</th><th>สถานะ</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($rows as $r): ?>
                <tr>
                    <td><?php if ($r['image']): ?><img class="thumb" src="<?= e(file_url($r['image'])) ?>" alt="" loading="lazy"><?php else: ?><span class="thumb"></span><?php endif; ?></td>
                    <td class="code"><a href="<?= e(url('asset_view.php', ['id' => $r['id']])) ?>"><?= e($r['asset_code']) ?></a></td>
                    <td><?= e($r['name']) ?>
                        <?php if ($r['pending_transfer']): ?><span class="sub"><?= badge('มีคำขอโอนรออนุมัติ', 'b-warn') ?></span><?php endif; ?>
                        <?php if ($r['open_request']): ?><span class="sub"><?= badge('กำลังดำเนินการซ่อม', 'b-info') ?></span><?php endif; ?>
                    </td>
                    <td class="hide-sm"><?= e($r['category_name'] ?: '-') ?></td>
                    <td class="hide-sm"><?= e($r['location'] ?: '-') ?></td>
                    <td><?= status_badge(asset_statuses(), $r['status']) ?></td>
                    <td class="actions">
                        <a class="btn btn-sm" href="<?= e(url('requests.php', ['new' => 'repair', 'asset_id' => $r['id']])) ?>"><?= icon('wrench') ?> แจ้งซ่อม</a>
                        <?php if (!$r['pending_transfer']): ?>
                            <a class="btn btn-sm" href="<?= e(url('transfer.php', ['new' => 1, 'asset_id' => $r['id']])) ?>"><?= icon('swap') ?> โอนย้าย</a>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$rows): ?><tr><td colspan="7" class="empty"><?= $q !== '' ? 'ไม่พบรายการที่ค้นหา' : 'ยังไม่มีครุภัณฑ์ในความถือครองของคุณ' ?></td></tr><?php endif; ?>
            </tbody>
        </table>
    </div>
    <?= pager_html($page, $pages, $total) ?>
</div>
<?php page_footer();
