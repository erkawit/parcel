<?php
/**
 * หน้าติดตามสถานะแจ้งซ่อม/ขอซื้อ (สาธารณะ — ดูได้อย่างเดียว ไม่สามารถแก้ไขข้อมูลได้)
 */
require dirname(__DIR__) . '/inc/bootstrap.php';
$pdo = db();

function mask_name($name)
{
    $parts = preg_split('/\s+/u', trim((string) $name));
    if (!$parts || $parts[0] === '') return '-';
    $first = $parts[0];
    $last = isset($parts[1]) ? mb_substr($parts[1], 0, 1) . '.' : '';
    return trim($first . ' ' . $last);
}

$q = mb_substr(get('q'), 0, 100);
$status = get('status');
$type = get('type');
$w = ['1=1'];
$p = [];
if ($q !== '') {
    $w[] = '(r.asset_name LIKE ? OR u.department LIKE ? OR r.id = ?)';
    array_push($p, "%$q%", "%$q%", (int) ltrim($q, '#'));
}
if (isset(request_statuses()[$status])) { $w[] = 'r.status = ?'; $p[] = $status; }
if (in_array($type, ['repair', 'purchase'], true)) { $w[] = 'r.request_type = ?'; $p[] = $type; }
$ws = implode(' AND ', $w);

$error = null;
$rows = [];
$total = 0;
$counts = [];
try {
    $st = $pdo->prepare("SELECT COUNT(*) FROM service_requests r LEFT JOIN users u ON u.id = r.user_id WHERE $ws");
    $st->execute($p);
    $total = (int) $st->fetchColumn();
    list($offset, $limit, $page, $pages) = paginate($total, 20);
    $st = $pdo->prepare("SELECT r.id, r.request_type, r.asset_name, r.status, r.admin_note, r.result_images, r.created_at, r.updated_at, u.full_name, u.department
        FROM service_requests r LEFT JOIN users u ON u.id = r.user_id WHERE $ws ORDER BY r.created_at DESC LIMIT $limit OFFSET $offset");
    $st->execute($p);
    $rows = $st->fetchAll();
    $counts = $pdo->query('SELECT status, COUNT(*) n FROM service_requests GROUP BY status')->fetchAll(PDO::FETCH_KEY_PAIR);
} catch (Throwable $e) {
    error_log('[parcel2] tracking: ' . $e->getMessage());
    $error = 'ขณะนี้ไม่สามารถแสดงข้อมูลได้ กรุณาลองใหม่ภายหลัง หรือแจ้งผู้ดูแลระบบ';
    $page = $pages = 1;
}
?>
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>ติดตามสถานะแจ้งซ่อม/ขอซื้อ | <?= e(app_name()) ?></title>
    <?= favicon_tags() ?>
    <link rel="stylesheet" href="<?= e(url('assets/css/app.css?v=' . APP_VERSION)) ?>">
    <script src="<?= e(url('assets/js/app.js?v=' . APP_VERSION)) ?>" defer></script>
</head>
<body>
<div class="main">
    <header class="topbar">
        <img src="<?= e(logo_url()) ?>" alt="" style="width:42px;height:42px;object-fit:contain">
        <div class="topbar-title">
            <small><?= e(app_name()) ?><?= agency_name() ? ' · ' . e(agency_name()) : '' ?></small>
            <h1>ติดตามสถานะแจ้งซ่อม / ขอซื้อ</h1>
        </div>
        <div class="topbar-right">
            <a class="btn btn-primary" href="<?= e(url(current_user() ? 'requests.php' : 'login.php')) ?>"><?= icon(current_user() ? 'wrench' : 'lock') ?> <?= current_user() ? 'เข้าระบบ / แจ้งซ่อม' : 'เข้าสู่ระบบ' ?></a>
        </div>
    </header>
    <main class="view" style="max-width:1200px;margin:0 auto;width:100%">
        <div class="grid-4">
            <?php foreach (['pending', 'in_progress', 'completed', 'rejected'] as $s): $label = request_statuses()[$s]; ?>
                <a class="stat <?= $s === 'completed' ? 'ok' : ($s === 'rejected' ? 'bad' : ($s === 'pending' ? 'gold' : '')) ?>" href="?status=<?= e($s) ?>"><small><?= e($label[0]) ?></small><b><?= number_format((int) ($counts[$s] ?? 0) + ($s === 'in_progress' ? (int) ($counts['approved'] ?? 0) : 0)) ?></b></a>
            <?php endforeach; ?>
        </div>

        <div class="card" style="margin-top:16px">
            <form class="toolbar" method="get">
                <label class="grow">ค้นหา<input type="search" name="q" value="<?= e($q) ?>" placeholder="เลขที่คำขอ, ชื่อรายการ, ห้อง/แผนก"></label>
                <label>ประเภท<select name="type" data-autosubmit><?= options(['repair' => 'แจ้งซ่อม', 'purchase' => 'ขอซื้อ'], $type, 'ทั้งหมด') ?></select></label>
                <label>สถานะ<select name="status" data-autosubmit><?= options(array_map(function ($s) { return $s[0]; }, request_statuses()), $status, 'ทั้งหมด') ?></select></label>
                <button class="btn btn-primary" type="submit"><?= icon('search') ?> ค้นหา</button>
            </form>
            <?php if ($error): ?>
                <div class="flash flash-error"><?= icon('alert') ?><span><?= e($error) ?></span></div>
            <?php else: ?>
            <div class="table-wrap"><table>
                <thead><tr><th>เลขที่</th><th>ประเภท</th><th>รายการ</th><th class="hide-sm">ผู้แจ้ง</th><th>วันที่แจ้ง</th><th>สถานะ</th><th class="hide-sm">ผลการดำเนินงาน</th></tr></thead>
                <tbody>
                <?php foreach ($rows as $r): $imgs = $r['result_images'] ? (json_decode($r['result_images'], true) ?: []) : []; ?>
                    <tr>
                        <td class="code">#<?= (int) $r['id'] ?></td>
                        <td><?= $r['request_type'] === 'repair' ? badge('แจ้งซ่อม', 'b-warn') : badge('ขอซื้อ', 'b-info') ?></td>
                        <td><?= e($r['asset_name']) ?></td>
                        <td class="hide-sm"><?= e(mask_name($r['full_name'])) ?><span class="sub"><?= e($r['department']) ?></span></td>
                        <td><?= e(thai_date($r['created_at'])) ?><span class="sub">อัปเดต <?= e(thai_date($r['updated_at'])) ?></span></td>
                        <td><?= status_badge(request_statuses(), $r['status']) ?></td>
                        <td class="hide-sm small"><?= e(mb_strimwidth((string) $r['admin_note'], 0, 120, '…')) ?>
                            <?php if ($imgs): ?><div class="gallery" style="margin-top:4px"><?php foreach (array_slice($imgs, 0, 3) as $img): ?><a href="<?= e(file_url($img)) ?>" target="_blank" rel="noopener"><img src="<?= e(file_url($img)) ?>" alt="" style="width:64px;height:36px"></a><?php endforeach; ?></div><?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                <?php if (!$rows): ?><tr><td colspan="7" class="empty">ไม่พบรายการ</td></tr><?php endif; ?>
                </tbody>
            </table></div>
            <?= pager_html($page, $pages, $total) ?>
            <?php endif; ?>
        </div>
    </main>
    <footer class="app-footer">
        <span><b><?= e(app_name()) ?></b></span>
        <span>หน้านี้แสดงข้อมูลเพื่อติดตามสถานะเท่านั้น · การปรับสถานะทำได้เฉพาะเจ้าหน้าที่ที่เข้าสู่ระบบ</span>
    </footer>
</div>
</body>
</html>
