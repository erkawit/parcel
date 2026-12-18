<?php
/**
 * API ขนาดเล็กสำหรับช่องค้นหาอัตโนมัติ (ตอบกลับ JSON)
 */
require __DIR__ . '/inc/bootstrap.php';
require_login();

$action = get('action');

if ($action === 'asset_search') {
    $q = mb_substr(get('q'), 0, 100);
    if (mb_strlen($q) < 2) json_out(['items' => []]);

    $mine = get('mine') === '1';
    if ($mine) {
        $where = 'a.holder_id = ?';
        $params = [uid()];
    } else {
        list($where, $params) = asset_scope();
    }
    $like = '%' . $q . '%';
    $st = db()->prepare("SELECT a.id, a.asset_code, a.name, a.location, a.purchase_price
        FROM assets a LEFT JOIN users h ON h.id = a.holder_id
        WHERE $where AND (a.asset_code LIKE ? OR a.name LIKE ? OR a.serial_number LIKE ?)
        ORDER BY a.asset_code LIMIT 20");
    $st->execute(array_merge($params, [$like, $like, $like]));
    $items = array_map(function ($r) {
        return ['id' => (int) $r['id'], 'code' => $r['asset_code'], 'name' => $r['name'], 'location' => $r['location'], 'price' => $r['purchase_price']];
    }, $st->fetchAll());
    json_out(['items' => $items]);
}

if ($action === 'notifications_read' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    db()->prepare('UPDATE notifications SET is_read = 1 WHERE user_id = ?')->execute([uid()]);
    json_out(['success' => true]);
}

json_out(['success' => false, 'message' => 'ไม่รู้จักคำสั่งนี้'], 400);
