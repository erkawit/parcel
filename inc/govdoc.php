<?php
/**
 * ตัวสร้างเอกสารราชการ (Word) ตามระเบียบสำนักนายกรัฐมนตรีว่าด้วยงานสารบรรณ
 * - บันทึกข้อความ : ครุฑสูง 1.5 ซม. ชิดซ้าย, หัวข้อ "บันทึกข้อความ" 29 pt
 * - หนังสือภายนอก : ครุฑสูง 3 ซม. กึ่งกลาง
 * - ประกาศ        : ครุฑสูง 3 ซม. กึ่งกลาง
 * กระดาษ A4 ขอบบน 2.5 ซม. ซ้าย 3 ซม. ขวา 2 ซม. ล่าง 2 ซม. อักษร TH SarabunIT๙ / TH SarabunPSK 16 pt
 */

use PhpOffice\PhpWord\PhpWord;
use PhpOffice\PhpWord\SimpleType\Jc;
use PhpOffice\PhpWord\Style\Language;

class GovDoc
{
    const CM = 567;          // twips ต่อ 1 ซม.
    const TEXT_W = 9072;     // ความกว้างพื้นที่พิมพ์ 16 ซม.

    public $word;
    public $font;
    private $garuda;

    public function __construct($font = null)
    {
        $this->font = $font ?: 'TH SarabunIT๙';
        $this->garuda = APP_ROOT . '/assets/doc/garuda.png';
        $w = new PhpWord();
        $w->setDefaultFontName($this->font);
        $w->setDefaultFontSize(16);
        $w->setDefaultParagraphStyle(['spaceBefore' => 0, 'spaceAfter' => 0, 'lineHeight' => 1.0]);
        $w->getSettings()->setThemeFontLang(new Language('th-TH', 'th-TH', 'th-TH'));
        $w->getDocInfo()->setCreator(app_name())->setCompany(agency_name());
        $this->word = $w;
    }

    /** เริ่มเอกสารใหม่ (หน้าใหม่) พร้อมเลขหน้า "- ๒ -" ตั้งแต่หน้าที่ 2 */
    public function section($pageNumbers = true)
    {
        $s = $this->word->addSection([
            'paperSize' => 'A4',
            'marginTop' => (int) (2.5 * self::CM), 'marginLeft' => 3 * self::CM, 'marginRight' => 2 * self::CM, 'marginBottom' => 2 * self::CM,
            'headerHeight' => self::CM, 'footerHeight' => (int) (0.8 * self::CM),
        ]);
        if ($pageNumbers) {
            $s->addHeader(\PhpOffice\PhpWord\Element\Header::FIRST);
            $h = $s->addHeader();
            $h->addPreserveText('- {PAGE} -', ['size' => 16], ['alignment' => Jc::CENTER]);
        } else {
            $s->addHeader(); // หัวกระดาษว่าง (ไม่ให้เลขหน้าจากเอกสารก่อนหน้าติดมา)
        }
        return $s;
    }

    // ------------------------------------------------------------------
    // ส่วนหัวเอกสาร
    // ------------------------------------------------------------------

    /** หัวบันทึกข้อความ */
    public function memoHeader($s, $unit, $no, $date, $subject, $to)
    {
        $t = $s->addTable(['borderSize' => 0, 'borderColor' => 'FFFFFF', 'cellMargin' => 0, 'layout' => 'fixed']);
        $t->addRow((int) (1.6 * self::CM));
        $t->addCell(3 * self::CM, ['valign' => 'bottom'])->addImage($this->garuda, ['height' => 42.5, 'width' => 37.8]);
        $t->addCell(self::TEXT_W - 6 * self::CM, ['valign' => 'bottom'])->addText('บันทึกข้อความ', ['bold' => true, 'size' => 29], ['alignment' => Jc::CENTER]);
        $t->addCell(3 * self::CM);

        $line = ['borderBottomSize' => 4, 'borderBottomColor' => '000000', 'borderBottomStyle' => 'dotted', 'spaceBefore' => 60];
        $p = $s->addTextRun($line);
        $p->addText('ส่วนราชการ', ['bold' => true, 'size' => 20]);
        $p->addText('  ' . $unit);

        $p = $s->addTextRun($line + ['tabs' => [new \PhpOffice\PhpWord\Style\Tab('left', 8 * self::CM)]]);
        $p->addText('ที่', ['bold' => true, 'size' => 20]);
        $p->addText('  ' . $no . "\t");
        $p->addText('วันที่', ['bold' => true, 'size' => 20]);
        $p->addText('  ' . $date);

        $p = $s->addTextRun($line);
        $p->addText('เรื่อง', ['bold' => true, 'size' => 20]);
        $p->addText('  ' . $subject);

        $p = $s->addTextRun(['spaceBefore' => 180, 'spaceAfter' => 60]);
        $p->addText('เรียน');
        $p->addText('  ' . $to);
    }

    /** หัวบันทึกข้อความหน้าต่อ (ใช้เมื่อขึ้นเอกสารใหม่ที่ต่อเนื่องจากฉบับเดิม) */
    public function memoContinue($s, $subject)
    {
        $s->addText('บันทึกข้อความ (ต่อ)', ['bold' => true], ['alignment' => Jc::CENTER]);
        $s->addText('เรื่อง  ' . $subject, null, ['spaceAfter' => 120]);
    }

    /** หัวหนังสือภายนอก */
    public function externalHeader($s, $no, array $addressLines, $date, $subject, $to, array $refs = [], array $attachments = [])
    {
        $s->addImage($this->garuda, ['height' => 85, 'width' => 75.6, 'alignment' => Jc::CENTER]);
        $t = $s->addTable(['borderSize' => 0, 'borderColor' => 'FFFFFF', 'cellMargin' => 0, 'layout' => 'fixed']);
        $t->addRow();
        $t->addCell((int) (self::TEXT_W * 0.55), ['valign' => 'top'])->addText('ที่ ' . $no);
        $c = $t->addCell((int) (self::TEXT_W * 0.45), ['valign' => 'top']);
        foreach ($addressLines as $l) {
            if (trim($l) !== '') $c->addText($l);
        }
        $s->addText($date, null, ['indentation' => ['left' => (int) (self::TEXT_W * 0.45)], 'spaceBefore' => 120, 'spaceAfter' => 120]);
        $this->labelLine($s, 'เรื่อง', $subject);
        $this->labelLine($s, 'เรียน', $to);
        foreach ($refs as $r) $this->labelLine($s, 'อ้างถึง', $r);
        if ($attachments) {
            $this->labelLine($s, 'สิ่งที่ส่งมาด้วย', count($attachments) === 1 ? $attachments[0] : '1. ' . $attachments[0]);
            for ($i = 1; $i < count($attachments); $i++) {
                $s->addText(($i + 1) . '. ' . $attachments[$i], null, ['indentation' => ['left' => (int) (2.5 * self::CM)]]);
            }
        }
        $s->addTextBreak(1, ['size' => 8]);
    }

    /** ส่วนท้ายหนังสือภายนอก: คำลงท้าย + ลงชื่อ + ส่วนราชการเจ้าของเรื่อง */
    public function externalFooter($s, $name, array $positions, $ownerUnit, $phone)
    {
        $s->addText('ขอแสดงความนับถือ', null, ['indentation' => ['left' => (int) (self::TEXT_W * 0.45)], 'spaceBefore' => 240]);
        $s->addTextBreak(2);
        $this->signLines($s, $name, $positions, 0.4);
        $s->addTextBreak(2);
        if ($ownerUnit) $s->addText($ownerUnit);
        if ($phone) $s->addText('โทร. ' . $phone);
    }

    /** หัวประกาศ */
    public function announceHeader($s, $agency, $subject)
    {
        $s->addImage($this->garuda, ['height' => 85, 'width' => 75.6, 'alignment' => Jc::CENTER]);
        $s->addText('ประกาศ' . $agency, ['bold' => true], ['alignment' => Jc::CENTER, 'spaceBefore' => 120]);
        $s->addText('เรื่อง  ' . $subject, ['bold' => true], ['alignment' => Jc::CENTER]);
        $s->addText('--------------------------------------------------', null, ['alignment' => Jc::CENTER, 'spaceAfter' => 120]);
    }

    /** หัวเรื่องของแบบฟอร์ม (กึ่งกลาง ตัวหนา) */
    public function title($s, $text, $size = 18, $after = 120)
    {
        $s->addText($text, ['bold' => true, 'size' => $size], ['alignment' => Jc::CENTER, 'spaceAfter' => $after]);
    }

    // ------------------------------------------------------------------
    // เนื้อหา
    // ------------------------------------------------------------------

    /** ย่อหน้าเนื้อหา: ย่อบรรทัดแรก 2.5 ซม. จัดแบบกระจายภาษาไทย */
    public function para($s, $text, $indentCm = 2.5, $opts = [])
    {
        $style = ['alignment' => Jc::THAI_DISTRIBUTE, 'indentation' => ['firstLine' => (int) ($indentCm * self::CM)]] + $opts;
        $s->addText($text, null, $style);
    }

    /** ย่อหน้าที่มีหัวข้อตัวหนา เช่น "1. เหตุผลความจำเป็น ..." */
    public function item($s, $label, $text, $indentCm = 2.5)
    {
        $p = $s->addTextRun(['alignment' => Jc::THAI_DISTRIBUTE, 'indentation' => ['firstLine' => (int) ($indentCm * self::CM)]]);
        $p->addText($label, ['bold' => true]);
        if ($text !== '') $p->addText(' ' . $text);
    }

    /** บรรทัดแบบ "เรื่อง  ข้อความ" (ป้ายตัวหนา) โดยบรรทัดถัดไปตรงกับข้อความ */
    public function labelLine($s, $label, $text)
    {
        $p = $s->addTextRun(['indentation' => ['left' => (int) (1.5 * self::CM), 'hanging' => (int) (1.5 * self::CM)], 'spaceAfter' => 60]);
        $p->addText($label);
        $p->addText('  ' . $text);
    }

    /** บรรทัดเว้นระยะ */
    public function gap($s, $n = 1)
    {
        $s->addTextBreak($n);
    }

    /** ลายมือชื่อ 1 คน (กึ่งกลางครึ่งขวาของหน้า) */
    public function signLines($s, $name, array $positions, $leftRatio = 0.4, $prefix = '')
    {
        $ind = ['indentation' => ['left' => (int) (self::TEXT_W * $leftRatio)], 'alignment' => Jc::CENTER];
        if ($prefix !== '') $s->addText($prefix, null, $ind);
        $s->addText('(' . ($name ?: '.............................................') . ')', null, $ind);
        foreach ($positions as $pos) {
            if (trim((string) $pos) !== '') $s->addText($pos, null, $ind);
        }
    }

    /**
     * ช่องลงนามสองฝั่ง (ซ้าย/ขวา) เช่น "เรียน ... เพื่อโปรดพิจารณา" | "อนุมัติตามเสนอ"
     * $left / $right = ['lines' => [ข้อความก่อนชื่อ], 'name' => ชื่อ, 'positions' => [ตำแหน่ง]]
     */
    public function signPair($s, array $left, array $right)
    {
        $t = $s->addTable(['borderSize' => 0, 'borderColor' => 'FFFFFF', 'cellMargin' => 40, 'layout' => 'fixed']);
        $t->addRow();
        foreach ([$left, $right] as $i => $b) {
            $c = $t->addCell((int) (self::TEXT_W / 2), ['valign' => 'top']);
            foreach (($b['lines'] ?? []) as $ln) {
                $c->addText($ln, is_array($ln) ? null : null, ['alignment' => ($b['align'] ?? ($i === 0 ? Jc::LEFT : Jc::CENTER))]);
            }
            if (!empty($b['name']) || !empty($b['positions'])) {
                $c->addTextBreak(2);
                $c->addText('(' . ($b['name'] ?: '.............................................') . ')', null, ['alignment' => Jc::CENTER]);
                foreach (($b['positions'] ?? []) as $pos) {
                    if (trim((string) $pos) !== '') $c->addText($pos, null, ['alignment' => Jc::CENTER]);
                }
            }
        }
        $s->addText('', ['size' => 2], ['spaceAfter' => 0, 'spaceBefore' => 0, 'lineHeight' => 0.5]);
    }

    /** ตารางมีเส้น: $widths เป็น ซม., $rows แถวแรกเป็นหัวตาราง */
    public function table($s, array $widthsCm, array $rows, array $aligns = [], $headerRows = 1, $fontSize = 16)
    {
        $t = $s->addTable(['borderSize' => 6, 'borderColor' => '000000', 'cellMargin' => 60, 'layout' => 'fixed']);
        foreach ($rows as $ri => $row) {
            $t->addRow();
            foreach ($row as $ci => $cell) {
                $span = 1;
                if (is_array($cell)) { $span = $cell['span'] ?? 1; $text = $cell['text']; $bold = !empty($cell['bold']); $al = $cell['align'] ?? null; }
                else { $text = (string) $cell; $bold = $ri < $headerRows; $al = null; }
                $w = 0;
                for ($k = 0; $k < $span; $k++) $w += $widthsCm[$ci + $k] ?? 2;
                $c = $t->addCell((int) ($w * self::CM), $span > 1 ? ['gridSpan' => $span, 'valign' => 'center'] : ['valign' => 'center']);
                $align = $al ?: ($ri < $headerRows ? Jc::CENTER : ($aligns[$ci] ?? Jc::LEFT));
                foreach (explode("\n", $text) as $line) {
                    $c->addText($line, ['bold' => $bold, 'size' => $fontSize], ['alignment' => $align]);
                }
            }
        }
        return $t;
    }

    /** บรรทัดตัวเลือกพร้อมช่องทำเครื่องหมาย (ใช้อักษร Wingdings 2 แบบเอกสารราชการ: R = ☑, £ = ☐) */
    public function checkLine($s, $checked, $text, $indentCm = 2)
    {
        $p = $s->addTextRun(['indentation' => ['left' => (int) ($indentCm * self::CM)]]);
        $p->addText($checked ? 'R' : '£', ['name' => 'Wingdings 2', 'size' => 16]);
        $p->addText('  ' . $text);
    }
}
