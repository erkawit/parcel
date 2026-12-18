<?php
/**
 * ชุดเอกสารจัดซื้อจัดจ้าง วิธีเฉพาะเจาะจง
 * ตาม พ.ร.บ.การจัดซื้อจัดจ้างและการบริหารพัสดุภาครัฐ พ.ศ. 2560 และระเบียบกระทรวงการคลังฯ พ.ศ. 2560
 *
 * repair / credit : รายงานขอซื้อขอจ้าง → ราคากลาง → คุณลักษณะเฉพาะ → หนังสือเชิญชวน → รายงานผลการพิจารณา
 *                   → ประกาศผู้ชนะ → ใบสั่งซื้อ/สั่งจ้าง → รายงานผลการตรวจรับ → ใบตรวจรับ → ขออนุมัติเบิกจ่าย
 * cash            : รายงานขอซื้อ (เงินทดรองราชการ) → คุณลักษณะเฉพาะ → รายงานผลการจัดซื้อและขออนุมัติเบิกจ่ายคืนเงินทดรอง
 */

require_once __DIR__ . '/documents.php';
require_once __DIR__ . '/govdoc.php';

use PhpOffice\PhpWord\SimpleType\Jc;

/** รายชื่อเอกสารที่ออกได้ตามประเภท: key => ชื่อเอกสาร */
function procurement_doc_list($type)
{
    if ($type === 'cash') {
        return [
            'report'      => 'บันทึกข้อความ รายงานขอซื้อ (เงินทดรองราชการ)',
            'tor'         => 'รายละเอียดคุณลักษณะเฉพาะของพัสดุ',
            'cash_result' => 'บันทึกข้อความ รายงานผลการจัดซื้อและขออนุมัติเบิกจ่ายเงินคืนเงินทดรองราชการ',
        ];
    }
    $v = $type === 'repair' ? 'จ้าง' : 'ซื้อ';
    return [
        'report'         => "บันทึกข้อความ รายงานขอ{$v} (ขออนุมัติ{$v})",
        'price'          => 'ตารางแสดงวงเงินงบประมาณที่ได้รับจัดสรรและราคากลาง',
        'tor'            => $type === 'repair' ? 'ขอบเขตของงาน (TOR)' : 'รายละเอียดคุณลักษณะเฉพาะของพัสดุ',
        'invite'         => 'หนังสือ ขอเชิญเสนอราคา (หนังสือภายนอก)',
        'result'         => "บันทึกข้อความ รายงานผลการพิจารณาและขออนุมัติสั่ง{$v}",
        'announce'       => 'ประกาศผู้ชนะการเสนอราคา',
        'po'             => "ใบสั่ง{$v}",
        'inspect_report' => 'บันทึกข้อความ รายงานผลการตรวจรับพัสดุ',
        'inspect_form'   => 'ใบตรวจรับพัสดุ',
        'pay'            => 'บันทึกข้อความ รายงานผลการพิจารณาและขออนุมัติเบิกจ่าย',
    ];
}

/** โหลดข้อมูลทั้งหมดที่เอกสารต้องใช้ */
function procurement_doc_data($id)
{
    $st = db()->prepare('SELECT * FROM procurements WHERE id = ?');
    $st->execute([(int) $id]);
    $p = $st->fetch();
    if (!$p) return null;
    $it = db()->prepare('SELECT pi.*, a.asset_code FROM procurement_items pi LEFT JOIN assets a ON a.id = pi.asset_id WHERE pi.procurement_id = ? ORDER BY pi.id');
    $it->execute([(int) $id]);
    $p['items'] = $it->fetchAll();

    $people = [];
    foreach (['requester_id', 'supply_officer_id', 'head_officer_id', 'director_id', 'chief_id', 'inspector_id', 'inspector2_id', 'inspector3_id'] as $f) {
        $people[$f] = ['name' => '', 'position' => ''];
        if (!empty($p[$f])) {
            $u = db()->prepare('SELECT full_name, position, position_level FROM users WHERE id = ?');
            $u->execute([(int) $p[$f]]);
            if ($r = $u->fetch()) {
                $people[$f] = ['name' => $r['full_name'], 'position' => trim($r['position'] . ($r['position_level'] ? ' ' . $r['position_level'] : ''))];
            }
        }
    }
    $p['people'] = $people;
    return $p;
}

/** ค่าตั้งเอกสาร + คำที่ใช้ซ้ำ */
function procurement_doc_ctx(array $p)
{
    $s = settings();
    $agency = ($s['agency_name'] ?? '') ?: app_name();
    $people = $p['people'];
    $isRepair = $p['type'] === 'repair';
    $c = [
        'agency'    => $agency,
        'unit'      => ($s['doc_unit'] ?? '') ?: $agency,
        'finance'   => ($s['finance_unit'] ?? '') ?: 'เจ้าหน้าที่',
        'address'   => preg_split('/\r?\n/', (string) ($s['agency_address'] ?? '')),
        'phone'     => (string) ($s['agency_phone'] ?? ''),
        'prefix'    => (string) ($s['doc_prefix'] ?? ''),
        'approver'  => ($s['approver_title'] ?? '') ?: ($people['director_id']['position'] ?: 'หัวหน้าหน่วยงานของรัฐ'),
        'chief'     => ($s['chief_title'] ?? '') ?: ($people['chief_id']['position'] ?: ''),
        'delegate'  => (string) ($s['delegation_text'] ?? ''),
        'v'         => $isRepair ? 'จ้าง' : 'ซื้อ',
        'vfull'     => $isRepair ? 'จัดจ้าง' : 'จัดซื้อ',
        'vendorWord'=> $isRepair ? 'ผู้รับจ้าง' : 'ผู้ขาย',
        'total'     => (float) $p['total_amount'],
        'totalText' => money($p['total_amount']) . ' บาท (' . baht_text($p['total_amount']) . ')',
        'refPrice'  => (float) ($p['reference_price'] ?: $p['total_amount']),
        'date'      => thai_date_full($p['doc_date']),
        'docNo'     => $p['doc_no'],
        'budget'    => ($p['budget_source'] ?: (($s['budget_default'] ?? '') ?: 'เงินงบประมาณประจำปีงบประมาณ พ.ศ. ' . $p['fiscal_year'])),
    ];
    $c['refText'] = money($c['refPrice']) . ' บาท (' . baht_text($c['refPrice']) . ')';
    $c['work'] = procurement_work_phrase($p, $c['vfull']);
    $c['itemsText'] = procurement_items_text($p['items']);
    $c['approveDate'] = thai_date_full($p['approve_date'] ?: $p['doc_date']);
    $c['inspectDate'] = thai_date_full($p['inspect_date'] ?: ($p['delivery_date'] ?: $p['doc_date']));
    $c['invoiceDate'] = thai_date_full($p['invoice_date'] ?: ($p['delivery_date'] ?: $p['doc_date']));
    $c['dueDate'] = $p['due_date'] ? thai_date_full($p['due_date']) : '';
    return $c;
}

/** ข้อความงาน เช่น "จ้างซ่อมแซมเครื่องคอมพิวเตอร์" จากเรื่อง "ขออนุมัติจ้างซ่อมแซมเครื่องคอมพิวเตอร์" */
function procurement_work_phrase(array $p, $vfull)
{
    $s = trim((string) $p['subject']);
    $s = preg_replace('/^(รายงานขออนุมัติ|รายงานขอ|ขออนุมัติ|ขอ)\s*/u', '', $s);
    if (!preg_match('/^(จัดซื้อ|จัดจ้าง|ซื้อ|จ้าง)/u', $s)) {
        $s = $vfull . $s;
    }
    return $s;
}

function procurement_items_text(array $items)
{
    $parts = [];
    foreach ($items as $i => $it) {
        $parts[] = (count($items) > 1 ? ($i + 1) . ') ' : '') . $it['item_name'] . ' จำนวน ' . number_format($it['quantity']) . ' ' . ($it['unit'] ?: 'รายการ')
            . ($it['spec'] ? ' (' . $it['spec'] . ')' : '');
    }
    return implode(' ', $parts);
}

/** คณะ/ผู้ตรวจรับพัสดุ: [[ชื่อ, ตำแหน่ง, บทบาท]] */
function procurement_inspectors(array $p)
{
    $pp = $p['people'];
    $list = [];
    foreach (['inspector_id', 'inspector2_id', 'inspector3_id'] as $f) {
        if ($pp[$f]['name']) $list[] = $pp[$f];
    }
    if (count($list) > 1) {
        foreach ($list as $i => &$x) $x['role'] = $i === 0 ? 'ประธานกรรมการ' : 'กรรมการ';
        unset($x);
    } elseif ($list) {
        $list[0]['role'] = 'ผู้ตรวจรับพัสดุ';
    }
    return $list;
}

/** สร้างไฟล์ Word: $docs = รายการ key ที่ต้องการ (ว่าง = ทั้งชุด) */
function procurement_build_word($id, array $docs = [])
{
    word_load();
    $p = procurement_doc_data($id);
    if (!$p) throw new RuntimeException('ไม่พบรายการ');
    $c = procurement_doc_ctx($p);
    $list = procurement_doc_list($p['type']);
    if (!$docs) $docs = array_keys($list);
    $g = new GovDoc(settings('doc_font') ?: 'TH SarabunIT๙');
    foreach ($docs as $key) {
        if (!isset($list[$key])) continue;
        $fn = 'pdoc_' . $key;
        $fn($g, $p, $c);
    }
    return [$g, $p];
}

// =====================================================================
// เอกสารแต่ละฉบับ
// =====================================================================

/** ลงนามชุดอนุมัติ: เจ้าหน้าที่ → หัวหน้าเจ้าหน้าที่ → ผู้มีอำนาจอนุมัติ → หัวหน้าส่วนราชการ */
function pdoc_approval_chain(GovDoc $g, $s, array $p, array $c, $approveWord = 'อนุมัติตามเสนอ', $chiefWord = 'เห็นชอบตามเสนอ', $headLine = '- เพื่อโปรดพิจารณาอนุมัติ')
{
    $pp = $p['people'];
    $g->gap($s, 1);
    $g->signLines($s, $pp['supply_officer_id']['name'], [$pp['supply_officer_id']['position'] ?: 'เจ้าหน้าที่']);
    $g->gap($s, 1);
    $g->signPair($s,
        ['lines' => ['เรียน  ' . $c['approver'], '     ' . $headLine], 'name' => $pp['head_officer_id']['name'], 'positions' => [$pp['head_officer_id']['position'] ?: 'หัวหน้าเจ้าหน้าที่']],
        ['lines' => [$approveWord], 'name' => $pp['director_id']['name'], 'positions' => [$c['approver']]]
    );
    if ($c['chief']) {
        $g->signPair($s,
            ['lines' => ['เรียน  ' . $c['chief'], '     - เพื่อโปรดทราบและพิจารณาให้ความเห็นชอบ'], 'name' => $pp['director_id']['name'], 'positions' => [$c['approver']]],
            ['lines' => [$chiefWord], 'name' => $pp['chief_id']['name'], 'positions' => [$c['chief']]]
        );
    }
}

function pdoc_method_text($total)
{
    if ($total <= 100000) {
        return 'ดำเนินการโดยวิธีเฉพาะเจาะจง เนื่องจากเป็นการจัดซื้อจัดจ้างพัสดุที่มีการผลิต จำหน่าย ก่อสร้าง หรือให้บริการทั่วไป และมีวงเงินในการจัดซื้อจัดจ้างครั้งหนึ่งไม่เกิน 100,000 บาท '
            . 'ตามพระราชบัญญัติการจัดซื้อจัดจ้างและการบริหารพัสดุภาครัฐ พ.ศ. 2560 มาตรา 56 วรรคหนึ่ง (2) (ข) และกฎกระทรวง กำหนดวงเงินการจัดซื้อจัดจ้างพัสดุโดยวิธีเฉพาะเจาะจง '
            . 'วงเงินการจัดซื้อจัดจ้างที่ไม่ทำข้อตกลงเป็นหนังสือ และวงเงินการจัดซื้อจัดจ้างในการแต่งตั้งผู้ตรวจรับพัสดุ พ.ศ. 2560 ข้อ 1';
    }
    return 'ดำเนินการโดยวิธีเฉพาะเจาะจง เนื่องจากเป็นการจัดซื้อจัดจ้างพัสดุที่มีการผลิต จำหน่าย ก่อสร้าง หรือให้บริการทั่วไป และมีวงเงินในการจัดซื้อจัดจ้างครั้งหนึ่งไม่เกิน 500,000 บาท '
        . 'ตามพระราชบัญญัติการจัดซื้อจัดจ้างและการบริหารพัสดุภาครัฐ พ.ศ. 2560 มาตรา 56 วรรคหนึ่ง (2) (ข) และกฎกระทรวง กำหนดวงเงินการจัดซื้อจัดจ้างพัสดุโดยวิธีเฉพาะเจาะจงฯ พ.ศ. 2560 ข้อ 1';
}

/** 1. รายงานขอซื้อ/ขอจ้าง (ระเบียบฯ ข้อ 22) */
function pdoc_report(GovDoc $g, array $p, array $c)
{
    if ($p['type'] === 'cash') {
        pdoc_report_cash($g, $p, $c);
        return;
    }
    $s = $g->section();
    $g->memoHeader($s, $c['unit'], $c['docNo'], $c['date'], $p['subject'], $c['approver']);
    $g->para($s, 'ด้วย' . $c['unit'] . ' มีความประสงค์จะ' . $c['work'] . ' โดยวิธีเฉพาะเจาะจง ซึ่งมีรายละเอียด ดังต่อไปนี้');
    $reason = trim((string) ($p['type'] === 'repair' ? $p['repair_reason'] : $p['buy_reason'])) ?: '-';
    $g->item($s, '1. เหตุผลและความจำเป็นที่ต้อง' . $c['vfull'], $reason);
    $g->item($s, '2. รายละเอียดของพัสดุ', trim((string) $p['spec_detail']) ?: $c['itemsText'] . ($p['warranty'] ? ' ' . (mb_strpos($p['warranty'], 'รับประกัน') === 0 ? '' : 'รับประกัน') . $p['warranty'] : ''));
    $g->item($s, '3. ราคากลางและรายละเอียดของราคากลาง', ($p['reference_source'] ? 'ราคาที่ได้มาจาก' . $p['reference_source'] . ' ' : '') . 'จำนวน ' . $c['refText'] . ' ตามเอกสารแนบท้าย');
    $g->item($s, '4. วงเงินที่จะ' . $c['v'], $c['budget'] . ' จำนวน ' . $c['totalText'] . ' รวมภาษีมูลค่าเพิ่มและค่าใช้จ่ายอื่นแล้ว');
    $g->item($s, '5. กำหนดเวลาที่ต้องการใช้พัสดุ', $c['dueDate'] ? 'ส่งมอบภายในวันที่ ' . $c['dueDate'] : 'ส่งมอบภายในระยะเวลาที่ตกลงกัน');
    $g->item($s, '6. วิธีที่จะ' . $c['v'] . 'และเหตุผลที่ต้อง' . $c['v'] . 'โดยวิธีนั้น', pdoc_method_text($c['total']));
    $g->item($s, '7. หลักเกณฑ์การพิจารณาคัดเลือกข้อเสนอ', 'พิจารณาคัดเลือกข้อเสนอโดยใช้เกณฑ์ราคา');
    $ins = procurement_inspectors($p);
    if (count($ins) > 1) {
        $txt = 'เพื่อให้เป็นไปตามพระราชบัญญัติการจัดซื้อจัดจ้างและการบริหารพัสดุภาครัฐ พ.ศ. 2560 มาตรา 100 จึงขอแต่งตั้งคณะกรรมการตรวจรับพัสดุ ประกอบด้วย';
        $g->item($s, '8. การขออนุมัติแต่งตั้งคณะกรรมการตรวจรับพัสดุ', $txt);
        foreach ($ins as $i => $x) {
            $s->addText(($i + 1) . ') ' . $x['name'] . ' ตำแหน่ง ' . $x['position'] . '  ' . $x['role'], null, ['indentation' => ['left' => (int) (2.5 * GovDoc::CM)]]);
        }
        $g->para($s, 'โดยให้มีอำนาจหน้าที่ตรวจรับพัสดุตามระเบียบกระทรวงการคลังว่าด้วยการจัดซื้อจัดจ้างและการบริหารพัสดุภาครัฐ พ.ศ. 2560 ข้อ 175');
    } else {
        $x = $ins[0] ?? ['name' => '.....................................', 'position' => '.....................................'];
        $g->item($s, '8. การขออนุมัติแต่งตั้งผู้ตรวจรับพัสดุ', 'เพื่อให้เป็นไปตามพระราชบัญญัติการจัดซื้อจัดจ้างและการบริหารพัสดุภาครัฐ พ.ศ. 2560 มาตรา 61 และกฎกระทรวงกำหนดวงเงินการจัดซื้อจัดจ้างพัสดุโดยวิธีเฉพาะเจาะจงฯ พ.ศ. 2560 ข้อ 5 '
            . 'จึงขอแต่งตั้ง ' . $x['name'] . ' ตำแหน่ง ' . $x['position'] . ' เป็นผู้ตรวจรับพัสดุ โดยให้มีอำนาจหน้าที่ตรวจรับพัสดุให้เป็นไปตามเงื่อนไขของข้อตกลง '
            . 'และระเบียบกระทรวงการคลังว่าด้วยการจัดซื้อจัดจ้างและการบริหารพัสดุภาครัฐ พ.ศ. 2560 ข้อ 175');
    }
    $g->para($s, 'จึงเรียนมาเพื่อโปรดพิจารณา หากเห็นชอบขอได้โปรด', 2.5, ['spaceBefore' => 120]);
    $g->para($s, '1. อนุมัติให้ดำเนินการตามรายละเอียดในรายงานขอ' . $c['v'] . 'ดังกล่าวข้างต้น' . ($c['delegate'] ? ' ' . $c['delegate'] : ''));
    $g->para($s, '2. อนุมัติให้ใช้บันทึกข้อความฉบับนี้แทนคำสั่งแต่งตั้ง' . (count($ins) > 1 ? 'คณะกรรมการ' : 'ผู้') . 'ตรวจรับพัสดุ');
    pdoc_approval_chain($g, $s, $p, $c);
}

/** 1 (เงินสด). รายงานขอซื้อ โดยใช้เงินทดรองราชการ */
function pdoc_report_cash(GovDoc $g, array $p, array $c)
{
    $pp = $p['people'];
    $s = $g->section();
    $g->memoHeader($s, $c['unit'], $c['docNo'], $c['date'], $p['subject'], $c['approver']);
    $reason = trim((string) $p['buy_reason']);
    $g->para($s, 'ด้วย' . $c['unit'] . ' มีความประสงค์จะ' . $c['work'] . ($reason ? ' เพื่อ' . preg_replace('/^เพื่อ/u', '', $reason) : '') . ' โดยวิธีเฉพาะเจาะจง ประจำปีงบประมาณ พ.ศ. ' . $p['fiscal_year'] . ' ซึ่งมีรายละเอียด ดังต่อไปนี้');
    $g->item($s, '1. รายละเอียดคุณลักษณะของพัสดุหรือขอบเขตของงาน', trim((string) $p['spec_detail']) ?: $c['itemsText']);
    $g->item($s, '2. วงเงินที่จะซื้อ', $c['totalText'] . ' รวมภาษีมูลค่าเพิ่มแล้ว');
    $g->item($s, '3. ราคากลางและรายละเอียดของราคากลางของพัสดุที่จะซื้อ', 'ให้ถือตามวงเงินข้อ 2 เป็นราคากลางของพัสดุในครั้งนี้');
    $g->item($s, '4. ผู้รับผิดชอบในการซื้อ', $pp['requester_id']['name'] . ($pp['requester_id']['position'] ? ' ตำแหน่ง ' . $pp['requester_id']['position'] : ''));
    $g->para($s, 'จึงเรียนมาเพื่อโปรดพิจารณา หากเห็นชอบขอได้โปรด', 2.5, ['spaceBefore' => 120]);
    $g->para($s, '1. เห็นชอบรายละเอียดคุณลักษณะเฉพาะของพัสดุหรือขอบเขตงานตามข้อ 1');
    $g->para($s, '2. อนุมัติให้ดำเนินการและมอบหมายผู้รับผิดชอบดำเนินการจัดซื้อ ตามรายละเอียดในรายงานขอซื้อดังกล่าวข้างต้น' . ($c['delegate'] ? ' ' . $c['delegate'] : ''));
    $g->para($s, '3. อนุมัติให้จ่ายเงินทดรองราชการชำระให้แก่ผู้ขาย');
    pdoc_approval_chain($g, $s, $p, $c);
}

/** 2. ตารางแสดงวงเงินงบประมาณที่ได้รับจัดสรรและราคากลาง (ราคาอ้างอิง) */
function pdoc_price(GovDoc $g, array $p, array $c)
{
    $pp = $p['people'];
    $s = $g->section(false);
    $g->title($s, 'ตารางแสดงวงเงินงบประมาณที่ได้รับจัดสรรและราคากลาง (ราคาอ้างอิง)');
    $g->title($s, 'ในการจัดซื้อจัดจ้างที่มิใช่งานก่อสร้าง', 16, 240);
    $rows = [
        ['1. ชื่อโครงการ', $c['work'] . ' จำนวน ' . count($p['items']) . ' รายการ'],
        ['2. หน่วยงานเจ้าของโครงการ', $c['agency']],
        ['3. วงเงินงบประมาณที่ได้รับจัดสรร', $c['totalText']],
        ['4. วันที่กำหนดราคากลาง (ราคาอ้างอิง)', $c['date']],
        ["5. แหล่งที่มาของราคากลาง\n(ราคาอ้างอิง)", ($p['reference_source'] ?: 'ราคาที่ได้จากการสืบราคาจากท้องตลาด') . "\nราคากลาง " . $c['refText']],
        ["6. รายชื่อเจ้าหน้าที่ผู้กำหนด\nราคากลาง (ราคาอ้างอิง)", '1) ' . ($pp['supply_officer_id']['name'] ?: '-') . '  ' . $pp['supply_officer_id']['position'] . "\n2) " . ($pp['head_officer_id']['name'] ?: '-') . '  ' . $pp['head_officer_id']['position']],
    ];
    $t = $s->addTable(['borderSize' => 6, 'borderColor' => '000000', 'cellMargin' => 80, 'layout' => 'fixed']);
    foreach ($rows as $r) {
        $t->addRow();
        $c1 = $t->addCell(6 * GovDoc::CM);
        foreach (explode("\n", $r[0]) as $l) $c1->addText($l, ['bold' => true]);
        $c2 = $t->addCell(10 * GovDoc::CM);
        foreach (explode("\n", $r[1]) as $l) $c2->addText($l);
    }
    $s->addText('หมายเหตุ: กำหนดตามพระราชบัญญัติการจัดซื้อจัดจ้างและการบริหารพัสดุภาครัฐ พ.ศ. 2560 มาตรา 4 "ราคากลาง"', ['size' => 14], ['spaceBefore' => 120]);
    // รายการพัสดุ
    $g->title($s, 'รายละเอียดราคากลาง', 16, 60);
    pdoc_items_table($g, $s, $p);
}

/** ตารางรายการพัสดุ (ใช้ร่วมหลายเอกสาร) */
function pdoc_items_table(GovDoc $g, $s, array $p, $size = 16)
{
    $rows = [['ลำดับ', 'รายการ', 'จำนวน', 'หน่วย', 'ราคาต่อหน่วย', 'จำนวนเงิน']];
    foreach ($p['items'] as $i => $it) {
        $rows[] = [(string) ($i + 1), $it['item_name'] . ($it['spec'] ? "\n" . $it['spec'] : '') . ($it['asset_code'] ? "\n(" . $it['asset_code'] . ')' : ''),
            number_format($it['quantity']), $it['unit'] ?: '-', money($it['unit_price']), money($it['total_price'])];
    }
    $rows[] = [['text' => 'รวมเป็นเงินทั้งสิ้น (' . baht_text($p['total_amount']) . ')', 'span' => 5, 'bold' => true, 'align' => Jc::RIGHT], ['text' => money($p['total_amount']), 'bold' => true, 'align' => Jc::RIGHT]];
    $g->table($s, [1.3, 7.2, 1.6, 1.6, 2.1, 2.2], $rows, [Jc::CENTER, Jc::LEFT, Jc::CENTER, Jc::CENTER, Jc::RIGHT, Jc::RIGHT], 1, $size);
}

/** 3. รายละเอียดคุณลักษณะเฉพาะ / ขอบเขตของงาน */
function pdoc_tor(GovDoc $g, array $p, array $c)
{
    $pp = $p['people'];
    $s = $g->section(false);
    $g->title($s, ($p['type'] === 'repair' ? 'ขอบเขตของงาน (Terms of Reference : TOR)' : 'รายละเอียดคุณลักษณะเฉพาะในการจัดซื้อ'));
    $g->title($s, $c['work'], 16, 240);
    $reason = trim((string) ($p['type'] === 'repair' ? $p['repair_reason'] : $p['buy_reason']));
    $lines = [
        ['1. ความเป็นมา / วัตถุประสงค์', $reason ?: 'เพื่อใช้ในราชการของ' . $c['agency']],
        ['2. คุณสมบัติของผู้เสนอราคา', 'เป็นบุคคลธรรมดาหรือนิติบุคคลที่มีอาชีพ' . ($p['type'] === 'repair' ? 'รับจ้างงานดังกล่าว' : 'ขายพัสดุดังกล่าว') . ' ไม่เป็นผู้ถูกระบุชื่อไว้ในบัญชีรายชื่อผู้ทิ้งงาน และมีคุณสมบัติครบถ้วนตามระเบียบกระทรวงการคลังว่าด้วยการจัดซื้อจัดจ้างและการบริหารพัสดุภาครัฐ พ.ศ. 2560'],
        ['3. รายละเอียดคุณลักษณะเฉพาะ / ขอบเขตงาน', trim((string) $p['spec_detail']) ?: 'ตามรายการดังต่อไปนี้ เป็นของแท้ ของใหม่ ไม่เคยผ่านการใช้งานมาก่อน'],
    ];
    foreach ($lines as $l) $g->item($s, $l[0], $l[1], 1.25);
    pdoc_items_table($g, $s, $p, 15);
    $more = [
        ['4. หลักเกณฑ์การพิจารณา', 'ใช้เกณฑ์ราคา'],
        ['5. วงเงินงบประมาณ', $c['totalText']],
        ['6. กำหนดส่งมอบ', $c['dueDate'] ? 'ภายในวันที่ ' . $c['dueDate'] . ' ณ ' . $c['agency'] : 'ภายในระยะเวลาที่ตกลง ณ ' . $c['agency']],
        ['7. การรับประกัน', $p['warranty'] ?: 'รับประกันความชำรุดบกพร่องไม่น้อยกว่า 1 ปี นับแต่วันที่ตรวจรับ'],
        ['8. เงื่อนไขการชำระเงิน', 'ชำระเงินเมื่อ' . ($p['type'] === 'repair' ? 'ผู้รับจ้างส่งมอบงาน' : 'ผู้ขายส่งมอบพัสดุ') . 'และผู้ตรวจรับพัสดุได้ตรวจรับถูกต้องครบถ้วนแล้ว'],
        ['9. อัตราค่าปรับ', ($p['penalty_rate'] ?: 'ร้อยละ 0.20 ต่อวัน ของราคาพัสดุที่ยังไม่ได้รับมอบ แต่ไม่ต่ำกว่าวันละ 100 บาท')],
    ];
    foreach ($more as $l) $g->item($s, $l[0], $l[1], 1.25);
    $g->gap($s, 2);
    $g->signLines($s, $pp['supply_officer_id']['name'], [$pp['supply_officer_id']['position'] ?: 'เจ้าหน้าที่', 'ผู้จัดทำรายละเอียด'], 0.4, 'ลงชื่อ..............................................');
}

/** 4. หนังสือภายนอก: ขอเชิญเสนอราคา */
function pdoc_invite(GovDoc $g, array $p, array $c)
{
    $pp = $p['people'];
    $s = $g->section();
    // เลขที่หนังสือออก ให้งานสารบรรณเป็นผู้ออกเลข (เว้นจุดไว้)
    $no = $c['prefix'] !== '' ? rtrim($c['prefix'], '/') . '/..........' : '..............................';
    $addr = array_merge([$c['agency']], array_filter($c['address']));
    $g->externalHeader($s, $no, $addr, $c['date'], 'ขอเชิญเสนอราคา' . preg_replace('/^(จัดซื้อ|จัดจ้าง)/u', '', $c['work']),
        $p['vendor_name'] ? 'ผู้จัดการ' . $p['vendor_name'] : 'ผู้ประกอบการ', [], [($p['type'] === 'repair' ? 'ขอบเขตของงาน' : 'รายละเอียดคุณลักษณะเฉพาะ') . ' จำนวน 1 ฉบับ']);
    $g->para($s, 'ด้วย' . $c['agency'] . ' มีความประสงค์จะ' . $c['work'] . ' จำนวน ' . count($p['items']) . ' รายการ โดยวิธีเฉพาะเจาะจง วงเงิน ' . $c['totalText']
        . ' รายละเอียดตามสิ่งที่ส่งมาด้วย');
    $g->para($s, $c['agency'] . ' พิจารณาแล้วเห็นว่าท่านเป็นผู้มีอาชีพ' . ($p['type'] === 'repair' ? 'รับจ้าง' : 'ขาย') . 'พัสดุดังกล่าวโดยตรง จึงขอเชิญท่านยื่นใบเสนอราคา'
        . ($c['dueDate'] ? ' โดยกำหนดส่งมอบภายในวันที่ ' . $c['dueDate'] : '') . ' ทั้งนี้ ราคาที่เสนอต้องรวมภาษีมูลค่าเพิ่ม ภาษีอื่น ค่าขนส่ง และค่าใช้จ่ายอื่นทั้งปวงแล้ว');
    $g->para($s, 'จึงเรียนมาเพื่อโปรดพิจารณาเสนอราคา');
    $g->externalFooter($s, $pp['director_id']['name'], [$c['approver']], $c['unit'] . ($c['finance'] && $c['finance'] !== 'เจ้าหน้าที่' ? ' ' . $c['finance'] : ''), $c['phone']);
}

/** 5. รายงานผลการพิจารณาและขออนุมัติสั่งซื้อ/สั่งจ้าง (ระเบียบฯ ข้อ 79) */
function pdoc_result(GovDoc $g, array $p, array $c)
{
    $s = $g->section();
    $g->memoHeader($s, $c['unit'], $c['docNo'], $c['approveDate'], 'รายงานผลการพิจารณาและขออนุมัติสั่ง' . $c['v'], $c['approver']);
    $g->para($s, 'ตามที่' . $c['unit'] . ' ได้อนุมัติให้ดำเนินการ' . $c['work'] . ' จำนวน ' . count($p['items']) . ' รายการ โดยวิธีเฉพาะเจาะจง วงเงิน ' . $c['totalText']
        . ' รายละเอียดตามบันทึกรายงานขอ' . $c['v'] . ' ลงวันที่ ' . $c['date'] . ' นั้น');
    $vendor = ($p['vendor_name'] ?: '.....................................') . ($p['vendor_address'] ? ' ตั้งอยู่เลขที่ ' . $p['vendor_address'] : '');
    $g->para($s, $c['finance'] . ' ได้ดำเนินการเจรจาตกลงราคากับผู้ประกอบการที่มีอาชีพ' . ($p['type'] === 'repair' ? 'รับจ้าง' : 'ขาย') . 'โดยตรง ตามระเบียบกระทรวงการคลังว่าด้วยการจัดซื้อจัดจ้างและการบริหารพัสดุภาครัฐ พ.ศ. 2560 ข้อ 79 ปรากฏว่า '
        . $vendor . ' เสนอราคาเป็นเงิน ' . $c['totalText'] . ' ซึ่งไม่สูงกว่าราคากลาง ' . $c['finance'] . 'พิจารณาแล้ว เห็นสมควร' . $c['v'] . 'จากผู้เสนอราคาดังกล่าว');
    $g->para($s, 'จึงเรียนมาเพื่อโปรดพิจารณา หากเห็นชอบขอได้โปรด', 2.5, ['spaceBefore' => 120]);
    $g->para($s, '1. อนุมัติให้สั่ง' . $c['v'] . 'จากผู้เสนอราคาดังกล่าว');
    if ($c['total'] <= 100000) {
        $g->para($s, '2. อนุมัติให้ใช้บันทึกข้อความฉบับนี้เป็นหลักฐานในการ' . $c['vfull'] . 'ครั้งนี้ ตามกฎกระทรวงฯ พ.ศ. 2560 ข้อ 4 ซึ่งกำหนดว่าการจัดซื้อจัดจ้างที่มีวงเงินไม่เกิน 100,000 บาท จะไม่ทำข้อตกลงเป็นหนังสือไว้ต่อกันก็ได้ แต่ต้องมีหลักฐานในการจัดซื้อจัดจ้าง');
    } else {
        $g->para($s, '2. ลงนามในใบสั่ง' . $c['v'] . 'ซึ่งเป็นข้อตกลงเป็นหนังสือ ตามระเบียบกระทรวงการคลังฯ พ.ศ. 2560 ข้อ 161 ที่แนบมาพร้อมนี้');
    }
    $g->para($s, '3. ลงนามในประกาศผู้ชนะการเสนอราคา เพื่อเผยแพร่ตามพระราชบัญญัติการจัดซื้อจัดจ้างและการบริหารพัสดุภาครัฐ พ.ศ. 2560 มาตรา 66');
    pdoc_approval_chain($g, $s, $p, $c);
}

/** 6. ประกาศผู้ชนะการเสนอราคา (มาตรา 66) */
function pdoc_announce(GovDoc $g, array $p, array $c)
{
    $pp = $p['people'];
    $s = $g->section(false);
    $g->announceHeader($s, $c['agency'], 'ประกาศผู้ชนะการเสนอราคา ' . $c['work'] . ' โดยวิธีเฉพาะเจาะจง');
    $g->para($s, 'ตามที่' . $c['agency'] . ' ได้มีโครงการ' . $c['work'] . ' โดยวิธีเฉพาะเจาะจง นั้น');
    $g->para($s, $c['itemsText'] . ' ผู้ได้รับการคัดเลือก ได้แก่ ' . ($p['vendor_name'] ?: '.....................................')
        . ' โดยเสนอราคา เป็นเงินทั้งสิ้น ' . $c['totalText'] . ' รวมภาษีมูลค่าเพิ่มและภาษีอื่น ค่าขนส่ง ค่าจดทะเบียน และค่าใช้จ่ายอื่น ๆ ทั้งปวง');
    $s->addText('ประกาศ ณ วันที่ ' . $c['approveDate'], null, ['indentation' => ['left' => 4 * GovDoc::CM], 'spaceBefore' => 240]);
    $g->gap($s, 3);
    $g->signLines($s, $pp['director_id']['name'], [$c['approver']]);
}

/** 7. ใบสั่งซื้อ / ใบสั่งจ้าง */
function pdoc_po(GovDoc $g, array $p, array $c)
{
    $pp = $p['people'];
    $s = $g->section(false);
    $g->title($s, 'ใบสั่ง' . $c['v'], 20, 120);
    $t = $s->addTable(['borderSize' => 6, 'borderColor' => '000000', 'cellMargin' => 80, 'layout' => 'fixed']);
    $t->addRow();
    $l = $t->addCell(8 * GovDoc::CM, ['valign' => 'top']);
    $l->addText($c['vendorWord'], ['bold' => true]);
    $l->addText($p['vendor_name'] ?: '.....................................');
    if ($p['vendor_address']) $l->addText('ที่อยู่ ' . $p['vendor_address']);
    if ($p['vendor_phone']) $l->addText('โทรศัพท์ ' . $p['vendor_phone']);
    if ($p['vendor_tax_id']) $l->addText('เลขประจำตัวผู้เสียภาษี ' . $p['vendor_tax_id']);
    $r = $t->addCell(8 * GovDoc::CM, ['valign' => 'top']);
    $r->addText('ใบสั่ง' . $c['v'] . 'เลขที่  ' . ($p['po_no'] ?: $c['docNo']), ['bold' => true]);
    $r->addText('วันที่  ' . thai_date_full($p['po_date'] ?: ($p['approve_date'] ?: $p['doc_date'])));
    $r->addText('ส่วนราชการ  ' . $c['agency']);
    foreach (array_filter($c['address']) as $a) $r->addText($a);
    if ($c['phone']) $r->addText('โทรศัพท์ ' . $c['phone']);
    $s->addTextBreak(1, ['size' => 8]);
    $g->para($s, 'ตามที่ ' . ($p['vendor_name'] ?: $c['vendorWord']) . ' ได้เสนอราคาไว้ต่อ' . $c['agency'] . ' ซึ่งได้รับราคาและตกลง' . $c['v'] . ' ตามรายการดังต่อไปนี้', 1.25);
    pdoc_items_table($g, $s, $p, 15);
    $s->addText('การสั่ง' . $c['v'] . 'อยู่ภายใต้เงื่อนไขต่อไปนี้', ['bold' => true], ['spaceBefore' => 120]);
    $conds = [
        'กำหนดส่งมอบ' . ($c['dueDate'] ? 'ภายในวันที่ ' . $c['dueDate'] : 'ภายในระยะเวลาที่ตกลงกัน') . ' ณ ' . $c['agency'],
        'ครบกำหนดส่งมอบแล้ว หาก' . $c['vendorWord'] . 'ไม่ส่งมอบหรือส่งมอบไม่ครบ ต้องชำระค่าปรับ' . ($p['penalty_rate'] ?: 'ในอัตราร้อยละ 0.20 ต่อวัน ของราคาที่ยังไม่ได้รับมอบ แต่ไม่ต่ำกว่าวันละ 100 บาท'),
        $c['vendorWord'] . 'ต้อง' . ($p['warranty'] ? (mb_strpos($p['warranty'], 'รับประกัน') === 0 ? '' : 'รับประกัน') . $p['warranty'] : 'รับประกันความชำรุดบกพร่องของพัสดุเป็นเวลาไม่น้อยกว่า 1 ปี นับถัดจากวันที่ตรวจรับ'),
        'ราคาที่ตกลงรวมภาษีมูลค่าเพิ่มและค่าใช้จ่ายอื่นทั้งปวงแล้ว และจะชำระเงินเมื่อผู้ตรวจรับพัสดุได้ตรวจรับถูกต้องครบถ้วนแล้ว',
    ];
    foreach ($conds as $i => $txt) $g->para($s, ($i + 1) . '. ' . $txt, 1.25);
    $g->gap($s, 1);
    $g->signPair($s,
        ['lines' => ['ลงชื่อ.......................................ผู้สั่ง' . $c['v']], 'align' => Jc::CENTER, 'name' => $pp['director_id']['name'], 'positions' => [$c['approver'], 'วันที่ ............................................']],
        ['lines' => ['ลงชื่อ.......................................ผู้รับใบสั่ง' . $c['v']], 'align' => Jc::CENTER, 'name' => '', 'positions' => ['ตำแหน่ง ......................................', 'วันที่ ............................................']]
    );
}

/** 8. รายงานผลการตรวจรับพัสดุ (ระเบียบฯ ข้อ 175) */
function pdoc_inspect_report(GovDoc $g, array $p, array $c)
{
    $pp = $p['people'];
    $s = $g->section();
    $g->memoHeader($s, $c['unit'], $c['docNo'], $c['inspectDate'], 'รายงานผลการตรวจรับพัสดุ', $c['approver']);
    $g->para($s, 'ตามที่' . $c['unit'] . ' อนุมัติให้' . $c['work'] . ' จำนวน ' . count($p['items']) . ' รายการ โดยวิธีเฉพาะเจาะจง ในราคา ' . $c['totalText']
        . ' รายละเอียดตามบันทึกรายงานผลการพิจารณาและขออนุมัติสั่ง' . $c['v'] . ' ลงวันที่ ' . $c['approveDate'] . ' นั้น');
    $ins = procurement_inspectors($p);
    $who = count($ins) > 1 ? 'คณะกรรมการตรวจรับพัสดุ' : 'ผู้ตรวจรับพัสดุ';
    $g->para($s, $who . ' ได้ทำการตรวจรับแล้ว ปรากฏว่า ' . ($p['vendor_name'] ?: $c['vendorWord']) . ' ได้ส่งมอบ' . ($p['type'] === 'repair' ? 'งาน' : 'พัสดุ') . 'ดังกล่าว ถูกต้องครบถ้วนตามที่ตกลงกันไว้แล้ว '
        . 'ปรากฏตามใบส่งของ/ใบแจ้งหนี้ เลขที่ ' . ($p['receipt_no'] ?: '..................') . ' ลงวันที่ ' . $c['invoiceDate'] . ' จำนวนเงิน ' . $c['totalText']
        . ' รายละเอียดตามใบตรวจรับพัสดุที่แนบท้ายนี้ จึงบันทึกไว้เป็นหลักฐาน');
    $g->para($s, 'จึงเรียนมาเพื่อโปรดทราบ', 2.5, ['spaceBefore' => 120]);
    $g->gap($s, 1);
    foreach ($ins ?: [['name' => '', 'position' => '', 'role' => 'ผู้ตรวจรับพัสดุ']] as $x) {
        $g->signLines($s, $x['name'], [$x['position'], $x['role']], 0.35, 'ลงชื่อ..............................................');
        $g->gap($s, 1);
    }
    $g->signPair($s,
        ['lines' => ['เรียน  ' . $c['approver'], '     - เพื่อโปรดทราบและเห็นควรรวมไว้เป็นหลักฐานในการเบิกจ่ายเงินต่อไป'], 'name' => $pp['head_officer_id']['name'], 'positions' => [$pp['head_officer_id']['position'] ?: 'หัวหน้าเจ้าหน้าที่']],
        ['lines' => ['ทราบ'], 'name' => $pp['director_id']['name'], 'positions' => [$c['approver']]]
    );
}

/** 9. ใบตรวจรับพัสดุ */
function pdoc_inspect_form(GovDoc $g, array $p, array $c)
{
    $s = $g->section(false);
    $g->title($s, 'ใบตรวจรับพัสดุ', 20, 60);
    $s->addText('เขียนที่ ' . $c['agency'], null, ['alignment' => Jc::RIGHT]);
    $s->addText('วันที่ ' . $c['inspectDate'], null, ['alignment' => Jc::RIGHT, 'spaceAfter' => 120]);
    $g->para($s, 'ตามบันทึกรายงานผลการพิจารณาและขออนุมัติสั่ง' . $c['v'] . ' ลงวันที่ ' . $c['approveDate'] . ' ' . $c['agency'] . ' ได้ตกลง' . $c['work']
        . ' กับ ' . ($p['vendor_name'] ?: $c['vendorWord']) . ' จำนวน ' . count($p['items']) . ' รายการ โดยวิธีเฉพาะเจาะจง เป็นเงิน ' . $c['totalText'] . ' นั้น');
    $ins = procurement_inspectors($p);
    $g->para($s, (count($ins) > 1 ? 'คณะกรรมการตรวจรับพัสดุ' : 'ผู้ตรวจรับพัสดุ') . ' ได้ตรวจรับพัสดุตามใบส่งของ/ใบแจ้งหนี้ เลขที่ ' . ($p['receipt_no'] ?: '..................')
        . ' ลงวันที่ ' . $c['invoiceDate'] . ' แล้ว ผลปรากฏดังนี้');
    pdoc_items_table($g, $s, $p, 15);
    $blocks = [
        'ประเภทผู้ขาย/ผู้รับจ้าง' => [[(int) $p['is_sme'] === 1, 'เป็นผู้ประกอบการวิสาหกิจขนาดกลางและขนาดย่อม (SMEs)'], [(int) $p['is_sme'] !== 1, 'ไม่เป็นผู้ประกอบการวิสาหกิจขนาดกลางและขนาดย่อม (SMEs)']],
        'ประเภทของพัสดุ' => [[(int) $p['is_local_made'] === 1, 'เป็นพัสดุที่ผลิตภายในประเทศ'], [(int) $p['is_local_made'] !== 1, 'เป็นพัสดุที่ผลิตหรือนำเข้าจากต่างประเทศ']],
        'ผลการตรวจรับ' => [[true, 'ถูกต้อง ครบถ้วนตามที่ตกลงกันไว้'], [false, 'ไม่ครบถ้วนตามที่ตกลงกันไว้']],
        'ค่าปรับ' => [[false, 'มีค่าปรับ'], [true, 'ไม่มีค่าปรับ']],
    ];
    foreach ($blocks as $h => $opts) {
        $s->addText($h, ['bold' => true], ['spaceBefore' => 120, 'indentation' => ['left' => (int) (1.25 * GovDoc::CM)]]);
        foreach ($opts as $o) $g->checkLine($s, $o[0], $o[1]);
    }
    $g->para($s, 'จึงได้ทำการตรวจรับไว้เป็นการถูกต้องแล้ว และให้ถือว่า' . $c['vendorWord'] . 'ได้ส่งมอบครบถ้วน ตั้งแต่วันที่ ' . $c['invoiceDate'], 1.25, ['spaceBefore' => 120]);
    $g->gap($s, 1);
    foreach ($ins ?: [['name' => '', 'position' => '', 'role' => 'ผู้ตรวจรับพัสดุ']] as $x) {
        $g->signLines($s, $x['name'], [$x['position'], $x['role']], 0.35, 'ลงชื่อ..............................................');
        $g->gap($s, 1);
    }
}

/** 10. รายงานผลการพิจารณาและขออนุมัติเบิกจ่าย */
function pdoc_pay(GovDoc $g, array $p, array $c)
{
    $pp = $p['people'];
    $s = $g->section();
    $g->memoHeader($s, $c['unit'], $c['docNo'], $c['inspectDate'], 'รายงานผลการพิจารณาและขออนุมัติเบิกจ่าย', $c['approver']);
    $g->para($s, 'ด้วยระเบียบกระทรวงการคลังว่าด้วยการจัดซื้อจัดจ้างและการบริหารพัสดุภาครัฐ พ.ศ. 2560 ข้อ 16 กำหนดว่า เมื่อสิ้นสุดกระบวนการจัดซื้อจัดจ้างในแต่ละโครงการ '
        . 'ให้หน่วยงานของรัฐจัดให้มีการบันทึกรายงานผลการพิจารณา รายละเอียดวิธีการและขั้นตอนการจัดซื้อจัดจ้าง พร้อมทั้งเอกสารหลักฐานประกอบ');
    $g->para($s, 'บัดนี้ ได้ดำเนินการ' . $c['work'] . ' จำนวน ' . count($p['items']) . ' รายการ โดยวิธีเฉพาะเจาะจงเรียบร้อยแล้ว จึงขอรายงานผลการพิจารณา ดังนี้');
    $g->para($s, '1. รายงานขออนุมัติ' . $c['v'] . ' เมื่อวันที่ ' . $c['date']);
    $g->para($s, '2. รายงานผลการพิจารณาและขออนุมัติสั่ง' . $c['v'] . ' เมื่อวันที่ ' . $c['approveDate']);
    $g->para($s, '3. ' . ($p['vendor_name'] ?: $c['vendorWord']) . ' ส่งมอบ' . ($p['type'] === 'repair' ? 'งาน' : 'พัสดุ') . 'ดังกล่าวแล้ว ตามใบส่งของ/ใบแจ้งหนี้ เลขที่ '
        . ($p['receipt_no'] ?: '..................') . ' ลงวันที่ ' . $c['invoiceDate'] . ' เป็นเงิน ' . $c['totalText']
        . ' และผู้ตรวจรับพัสดุได้ตรวจรับพร้อมรายงานผลการตรวจรับพัสดุแล้ว รายละเอียดตามเอกสารที่แนบมาพร้อมนี้');
    $g->para($s, 'จึงเรียนมาเพื่อโปรดทราบ และอนุมัติเบิกจ่ายเงินให้แก่' . $c['vendorWord'] . ' ต่อไป', 2.5, ['spaceBefore' => 120]);
    $g->signPair($s,
        ['lines' => [''], 'name' => $pp['head_officer_id']['name'] ?: $pp['supply_officer_id']['name'], 'positions' => [$pp['head_officer_id']['position'] ?: ($pp['supply_officer_id']['position'] ?: 'เจ้าหน้าที่')]],
        ['lines' => ['อนุมัติเบิกจ่ายเงิน'], 'name' => $pp['director_id']['name'], 'positions' => [$c['approver']]]
    );
    if ($c['chief']) {
        $g->signPair($s,
            ['lines' => ['เรียน  ' . $c['chief'], '     - เพื่อโปรดทราบ'], 'name' => $pp['director_id']['name'], 'positions' => [$c['approver']]],
            ['lines' => ['ทราบ'], 'name' => $pp['chief_id']['name'], 'positions' => [$c['chief']]]
        );
    }
}

/** 3 (เงินสด). รายงานผลการจัดซื้อและขออนุมัติเบิกจ่ายเงินคืนเงินทดรองราชการ */
function pdoc_cash_result(GovDoc $g, array $p, array $c)
{
    $pp = $p['people'];
    $s = $g->section();
    $g->memoHeader($s, $c['unit'], $c['docNo'], $c['invoiceDate'], 'รายงานผลการจัดซื้อและขออนุมัติเบิกจ่ายเงินคืนเงินทดรองราชการ', $c['approver']);
    $g->para($s, 'ตามที่' . $c['approver'] . ' อนุมัติให้' . $c['work'] . ' รายการ ' . $c['itemsText'] . ' โดยวิธีเฉพาะเจาะจง ในราคา ' . $c['totalText']
        . ' รวมภาษีมูลค่าเพิ่มแล้ว ตามรายงานขอซื้อ ลงวันที่ ' . $c['date'] . ' นั้น จึงขอรายงานผลการจัดซื้อ ดังนี้');
    $g->para($s, 'ผู้ได้รับมอบหมายได้ดำเนินการจัดซื้อกับ ' . ($p['vendor_name'] ?: '..................') . ' แล้ว โดยเห็นว่าเป็นราคาที่เหมาะสม และได้จ่ายเงินทดรองราชการชำระให้แก่ผู้ขายเรียบร้อยแล้ว '
        . 'ปรากฏตามต้นฉบับใบเสร็จรับเงิน/ใบกำกับภาษี เลขที่ ' . ($p['receipt_no'] ?: '..................') . ' ลงวันที่ ' . $c['invoiceDate'] . ' จำนวนเงิน ' . $c['totalText']
        . ' และได้รับมอบพัสดุไว้ถูกต้องครบถ้วนแล้ว จึงเห็นควรอนุมัติเบิกจ่ายเงินเพื่อคืนเงินทดรองราชการต่อไป');
    $g->para($s, 'จึงเรียนมาเพื่อโปรดพิจารณา', 2.5, ['spaceBefore' => 120]);
    $g->gap($s, 1);
    $g->signLines($s, $pp['supply_officer_id']['name'], [$pp['supply_officer_id']['position'] ?: 'เจ้าหน้าที่']);
    $g->gap($s, 1);
    $g->signPair($s,
        ['lines' => ['เรียน  ' . $c['approver'], '     - เพื่อโปรดทราบ เห็นควรรวมไว้เป็นหลักฐาน', '     - อนุมัติเบิกจ่ายเงินเพื่อคืนเงินทดรองราชการต่อไป'], 'name' => $pp['head_officer_id']['name'], 'positions' => [$pp['head_officer_id']['position'] ?: 'หัวหน้าเจ้าหน้าที่']],
        ['lines' => ['- ทราบ', '- อนุมัติตามเสนอ'], 'name' => $pp['director_id']['name'], 'positions' => [$c['approver']]]
    );
    if ($c['chief']) {
        $g->signPair($s,
            ['lines' => ['เรียน  ' . $c['chief'], '     - เพื่อโปรดทราบและพิจารณาให้ความเห็นชอบ'], 'name' => $pp['director_id']['name'], 'positions' => [$c['approver']]],
            ['lines' => ['- ทราบ', '- เห็นชอบตามเสนอ'], 'name' => $pp['chief_id']['name'], 'positions' => [$c['chief']]]
        );
    }
}
