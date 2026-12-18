<?php
/**
 * สร้างเอกสาร Word จากแม่แบบ (ใช้ PhpWord ชุดเดียวกับระบบเดิม)
 */

function word_available()
{
    return is_file(APP_ROOT . '/vendor/autoload.php') && class_exists('ZipArchive');
}

function word_load()
{
    if (!word_available()) {
        throw new RuntimeException('ระบบยังไม่ได้ติดตั้งชุดสร้างเอกสาร Word (โฟลเดอร์ vendor) หรือ PHP ไม่ได้เปิด zip extension');
    }
    require_once APP_ROOT . '/vendor/autoload.php';
    // ป้องกันอักขระพิเศษ (&, <) ทำให้ไฟล์ Word เสีย
    \PhpOffice\PhpWord\Settings::setOutputEscapingEnabled(true);
}

/** ส่งเอกสารให้ผู้ใช้ดาวน์โหลด แล้วจบการทำงาน */
function word_stream($processor, $filename)
{
    $tmp = tempnam(sys_get_temp_dir(), 'doc');
    $processor->saveAs($tmp);
    $safe = preg_replace('/[^\p{L}\p{N}_\-. ]+/u', '_', $filename);
    header_remove('Content-Security-Policy');
    header('Content-Type: application/vnd.openxmlformats-officedocument.wordprocessingml.document');
    header('Content-Disposition: attachment; filename="document.docx"; filename*=UTF-8\'\'' . rawurlencode($safe));
    header('Content-Length: ' . filesize($tmp));
    header('Cache-Control: private, no-store');
    readfile($tmp);
    @unlink($tmp);
    exit;
}

/** ชื่อผู้อำนวยการ (ใช้ลงท้ายเอกสาร) */
function director_name()
{
    $n = db()->query("SELECT full_name FROM users WHERE status = 1 AND (role = 'director' OR position LIKE '%ผู้อำนวยการ%') ORDER BY role = 'director' DESC LIMIT 1")->fetchColumn();
    return $n ?: '......................................................';
}

function baht_text($amount)
{
    $amount = number_format((float) $amount, 2, '.', '');
    list($int, $frac) = explode('.', $amount);
    $ret = '';
    $b = thai_read_number($int);
    if ($b !== '') $ret .= $b . 'บาท';
    $s = thai_read_number($frac);
    $ret .= $s !== '' ? $s . 'สตางค์' : 'ถ้วน';
    return $ret === 'ถ้วน' ? 'ศูนย์บาทถ้วน' : $ret;
}

function thai_read_number($number)
{
    $pos = ['', 'สิบ', 'ร้อย', 'พัน', 'หมื่น', 'แสน'];
    $num = ['', 'หนึ่ง', 'สอง', 'สาม', 'สี่', 'ห้า', 'หก', 'เจ็ด', 'แปด', 'เก้า'];
    $number = ltrim((string) $number, '0');
    if ($number === '') return '';
    if (strlen($number) > 6) {
        $head = substr($number, 0, -6);
        $tail = substr($number, -6);
        return thai_read_number($head) . 'ล้าน' . thai_read_number($tail);
    }
    $ret = '';
    $len = strlen($number);
    for ($i = 0; $i < $len; $i++) {
        $d = (int) $number[$i];
        $p = $len - $i - 1;
        if ($d === 0) continue;
        if ($p === 1 && $d === 2) $ret .= 'ยี่';
        elseif ($p === 1 && $d === 1) $ret .= '';
        elseif ($p === 0 && $d === 1 && $len > 1) $ret .= 'เอ็ด';
        else $ret .= $num[$d];
        $ret .= $pos[$p];
    }
    return $ret;
}
