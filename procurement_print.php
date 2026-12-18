<?php
/**
 * ส่งออกเอกสารจัดซื้อจัดจ้างเป็นไฟล์ Word (.docx)
 *   ?id=รายการ            → ทั้งชุดในไฟล์เดียว
 *   ?id=รายการ&doc=report → เฉพาะเอกสารที่เลือก
 */
require __DIR__ . '/inc/bootstrap.php';
require __DIR__ . '/inc/procurement_docs.php';
require_login();

$id = (int) get('id');
$st = db()->prepare('SELECT id, type, doc_no, requester_id FROM procurements WHERE id = ?');
$st->execute([$id]);
$row = $st->fetch();
if (!$row || (!has_role('admin', 'supply_officer', 'director', 'department_head') && (int) $row['requester_id'] !== uid())) {
    flash('error', 'ไม่พบรายการ หรือคุณไม่มีสิทธิ์');
    redirect('procurement.php');
}
$doc = get('doc');
$list = procurement_doc_list($row['type']);
$docs = ($doc !== '' && isset($list[$doc])) ? [$doc] : [];

try {
    list($g) = procurement_build_word($id, $docs);
    log_activity(uid(), 'procurement_print', 'ส่งออกเอกสาร ' . $row['doc_no'] . ($docs ? ' (' . $list[$doc] . ')' : ' (ทั้งชุด)'));
    $tmp = tempnam(sys_get_temp_dir(), 'pdoc');
    \PhpOffice\PhpWord\IOFactory::createWriter($g->word, 'Word2007')->save($tmp);
    $name = preg_replace('/[\\\\\/:*?"<>|]+/', '-', $row['doc_no']) . ($docs ? '_' . $doc : '_ชุดเอกสาร') . '.docx';
    header_remove('Content-Security-Policy');
    header('Content-Type: application/vnd.openxmlformats-officedocument.wordprocessingml.document');
    header('Content-Disposition: attachment; filename="procurement.docx"; filename*=UTF-8\'\'' . rawurlencode($name));
    header('Content-Length: ' . filesize($tmp));
    header('Cache-Control: private, no-store');
    readfile($tmp);
    @unlink($tmp);
    exit;
} catch (Throwable $e) {
    error_log('[parcel2] procurement_print: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    flash('error', 'สร้างเอกสารไม่สำเร็จ: ' . $e->getMessage());
    redirect('procurement_form.php', ['view' => $id]);
}
