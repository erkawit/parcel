<?php
/**
 * ดาวน์โหลดบันทึกข้อความแจ้งซ่อม / ขอซื้อ (สร้างจากแม่แบบ Word ทุกครั้ง ไม่เก็บไฟล์ค้างไว้บนเครื่อง)
 */
require __DIR__ . '/inc/bootstrap.php';
require __DIR__ . '/inc/documents.php';
require_login();
$pdo = db();

$id = (int) get('id');
$st = $pdo->prepare('SELECT r.*, u.full_name, u.department, u.position, u.position_level FROM service_requests r LEFT JOIN users u ON u.id = r.user_id WHERE r.id = ?');
$st->execute([$id]);
$r = $st->fetch();
if (!$r || ((int) $r['user_id'] !== uid() && !can_update_requests())) {
    flash('error', 'ไม่พบคำขอ หรือคุณไม่มีสิทธิ์');
    redirect('requests.php');
}

$isRepair = $r['request_type'] === 'repair';
$template = APP_ROOT . '/templates/' . ($isRepair ? 'template_request_maintain.docx' : 'template_request_buy.docx');
try {
    word_load();
    if (!is_file($template)) throw new RuntimeException('ไม่พบไฟล์แม่แบบ ' . basename($template) . ' ในโฟลเดอร์ templates');
    $unit = '';
    if ($r['type_asset']) {
        $s = $pdo->prepare('SELECT type_volume FROM type_volume WHERE id = ?');
        $s->execute([$r['type_asset']]);
        $unit = (string) $s->fetchColumn();
    }
    $t = new \PhpOffice\PhpWord\TemplateProcessor($template);
    $t->setValue('court', agency_name() ?: app_name());
    $t->setValue('date_create', thai_date_full($r['created_at']));
    $t->setValue('department', $r['department'] ?? '');
    $t->setValue('full_name', $r['full_name'] ?? '');
    $t->setValue('fullname', $r['full_name'] ?? '');
    $t->setValue('position', $r['position'] ?? '');
    $t->setValue('position_level', $r['position_level'] ? ' ' . $r['position_level'] : '');
    $t->setValue('asset_name', $r['asset_name'] ?? '');
    $t->setValue('asset_description', $r['asset_description'] ? ' ' . $r['asset_description'] : '');
    $t->setValue('director', director_name());
    if ($isRepair) {
        $t->setValue('details_maintain', $r['details'] ?? '');
    } else {
        $t->setValue('details', $r['details'] ?? '');
        $t->setValue('details_buy', $r['details_buy'] ?? '');
        $t->setValue('asset_volume', (string) $r['asset_volume']);
        $t->setValue('type_asset', $unit);
    }
    word_stream($t, ($isRepair ? 'แจ้งซ่อม_' : 'ขอซื้อ_') . $id . '.docx');
} catch (Throwable $e) {
    error_log('[parcel2] request_doc: ' . $e->getMessage());
    flash('error', 'สร้างเอกสารไม่สำเร็จ: ' . $e->getMessage());
    redirect('request_view.php', ['id' => $id]);
}
