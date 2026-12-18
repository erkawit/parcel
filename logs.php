<?php
require __DIR__ . '/inc/bootstrap.php';
require_role('admin');
$pdo = db();

$q = mb_substr(get('q'), 0, 100);
$user = int_or_null(get('user'));
$from = date_or_null(get('from'));
$to = date_or_null(get('to'));
$w = ['1=1'];
$p = [];
if ($q !== '') { $w[] = '(l.description LIKE ? OR l.action LIKE ? OR l.ip_address LIKE ?)'; array_push($p, "%$q%", "%$q%", "%$q%"); }
if ($user) { $w[] = 'l.user_id = ?'; $p[] = $user; }
if ($from) { $w[] = 'l.created_at >= ?'; $p[] = $from . ' 00:00:00'; }
if ($to) { $w[] = 'l.created_at <= ?'; $p[] = $to . ' 23:59:59'; }
$ws = implode(' AND ', $w);

$st = $pdo->prepare("SELECT COUNT(*) FROM activity_logs l WHERE $ws");
$st->execute($p);
$total = (int) $st->fetchColumn();
list($offset, $limit, $page, $pages) = paginate($total, 50);
$st = $pdo->prepare("SELECT l.*, u.full_name, u.username FROM activity_logs l LEFT JOIN users u ON u.id = l.user_id WHERE $ws ORDER BY l.id DESC LIMIT $limit OFFSET $offset");
$st->execute($p);
$rows = $st->fetchAll();
$users = $pdo->query('SELECT id, full_name FROM users ORDER BY full_name')->fetchAll(PDO::FETCH_KEY_PAIR);

$fails = $pdo->query('SELECT username, ip_address, COUNT(*) n, MAX(created_at) last_at FROM login_attempts WHERE success = 0 AND created_at > (NOW() - INTERVAL 1 DAY) GROUP BY username, ip_address ORDER BY n DESC LIMIT 10')->fetchAll();

page_header('ประวัติการใช้งาน', 'logs');
?>
<?php if ($fails): ?>
<div class="card">
    <?= card_head('เข้าสู่ระบบไม่สำเร็จ (24 ชั่วโมงล่าสุด)') ?>
    <div class="table-wrap"><table>
        <thead><tr><th>ชื่อผู้ใช้ที่กรอก</th><th>IP</th><th class="num">จำนวนครั้ง</th><th>ล่าสุด</th></tr></thead>
        <tbody><?php foreach ($fails as $f): ?><tr><td><?= e($f['username']) ?></td><td><?= e($f['ip_address']) ?></td><td class="num"><?= (int) $f['n'] ?></td><td><?= e(thai_date($f['last_at'], true)) ?></td></tr><?php endforeach; ?></tbody>
    </table></div>
</div>
<?php endif; ?>
<div class="card">
    <form class="toolbar" method="get">
        <label class="grow">ค้นหา<input type="search" name="q" value="<?= e($q) ?>" placeholder="รายละเอียด, การกระทำ, IP"></label>
        <label>ผู้ใช้<select name="user"><?= options($users, $user, 'ทั้งหมด') ?></select></label>
        <label>ตั้งแต่<input type="date" name="from" value="<?= e($from) ?>"></label>
        <label>ถึง<input type="date" name="to" value="<?= e($to) ?>"></label>
        <button class="btn btn-primary" type="submit"><?= icon('search') ?></button>
    </form>
    <div class="table-wrap"><table>
        <thead><tr><th>เวลา</th><th>ผู้ใช้</th><th>รายละเอียด</th><th class="hide-sm">IP</th></tr></thead>
        <tbody>
        <?php foreach ($rows as $r): ?>
            <tr><td class="small" style="white-space:nowrap"><?= e(thai_date($r['created_at'], true)) ?></td><td><?= e($r['full_name'] ?: '-') ?></td>
                <td><?= e($r['description']) ?><span class="sub"><?= e($r['action']) ?></span></td><td class="hide-sm small"><?= e($r['ip_address']) ?></td></tr>
        <?php endforeach; ?>
        <?php if (!$rows): ?><tr><td colspan="4" class="empty">ไม่พบข้อมูล</td></tr><?php endif; ?>
        </tbody>
    </table></div>
    <?= pager_html($page, $pages, $total) ?>
</div>
<?php page_footer();
