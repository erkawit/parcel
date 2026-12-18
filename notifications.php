<?php
require __DIR__ . '/inc/bootstrap.php';
require_login();
$pdo = db();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (post('action') === 'read_all') {
        $pdo->prepare('UPDATE notifications SET is_read = 1 WHERE user_id = ?')->execute([uid()]);
        flash('success', 'ทำเครื่องหมายว่าอ่านแล้วทั้งหมด');
    }
    if (post('action') === 'clear') {
        $pdo->prepare('DELETE FROM notifications WHERE user_id = ? AND is_read = 1')->execute([uid()]);
        flash('success', 'ลบการแจ้งเตือนที่อ่านแล้ว');
    }
    redirect('notifications.php');
}

// เปิดลิงก์จากการแจ้งเตือน: ทำเครื่องหมายอ่านแล้ว แล้วไปหน้าที่เกี่ยวข้อง (เฉพาะหน้าในระบบ)
if (get('open')) {
    $st = $pdo->prepare('SELECT link FROM notifications WHERE id = ? AND user_id = ?');
    $st->execute([(int) get('open'), uid()]);
    $link = (string) $st->fetchColumn();
    $pdo->prepare('UPDATE notifications SET is_read = 1 WHERE id = ? AND user_id = ?')->execute([(int) get('open'), uid()]);
    if ($link !== '' && preg_match('#^[a-z_]+\.php(\?[^\s]*)?(\#\w+)?$#i', $link)) {
        header('Location: ' . url($link));
        exit;
    }
    redirect('notifications.php');
}

$st = $pdo->prepare('SELECT COUNT(*) FROM notifications WHERE user_id = ?');
$st->execute([uid()]);
$total = (int) $st->fetchColumn();
list($offset, $limit, $page, $pages) = paginate($total, 30);
$st = $pdo->prepare("SELECT * FROM notifications WHERE user_id = ? ORDER BY is_read ASC, created_at DESC LIMIT $limit OFFSET $offset");
$st->execute([uid()]);
$rows = $st->fetchAll();
$typeCls = ['info' => 'b-info', 'success' => 'b-ok', 'warning' => 'b-warn', 'danger' => 'b-bad'];

page_header('การแจ้งเตือน', 'notifications');
?>
<div class="page-actions">
    <form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="action" value="read_all"><button class="btn" type="submit"><?= icon('check') ?> อ่านแล้วทั้งหมด</button></form>
    <form method="post" class="inline" data-confirm="ลบการแจ้งเตือนที่อ่านแล้วทั้งหมด?"><?= csrf_field() ?><input type="hidden" name="action" value="clear"><button class="btn" type="submit"><?= icon('trash') ?> ลบที่อ่านแล้ว</button></form>
</div>
<div class="card">
    <div class="table-wrap"><table><tbody>
        <?php foreach ($rows as $n): ?>
            <tr style="<?= (int) $n['is_read'] ? '' : 'font-weight:600;background:var(--gold-soft)' ?>">
                <td style="width:12px"><?= (int) $n['is_read'] ? '' : '●' ?></td>
                <td><a href="<?= e(url('notifications.php', ['open' => $n['id']])) ?>" style="text-decoration:none"><?= e($n['title']) ?></a><span class="sub"><?= e($n['message']) ?></span></td>
                <td class="num small muted"><?= e(thai_date($n['created_at'], true)) ?></td>
            </tr>
        <?php endforeach; ?>
        <?php if (!$rows): ?><tr><td class="empty"><?= icon('bell') ?><p>ไม่มีการแจ้งเตือน</p></td></tr><?php endif; ?>
    </tbody></table></div>
    <?= pager_html($page, $pages, $total) ?>
</div>
<?php page_footer();
