<?php
/**
 * คู่มือการใช้งาน
 *   manual.php            → อ่านในระบบ (กรองตามบทบาทได้)
 *   manual.php?print=front → ปก คำนำ สารบัญ (ใช้สร้าง PDF)
 *   manual.php?print=body  → เนื้อหา (ใช้สร้าง PDF)
 */
require __DIR__ . '/inc/bootstrap.php';
$M = require __DIR__ . '/inc/manual_content.php';
$print = get('print');
if (!in_array($print, ['front', 'body'], true)) {
    require_login();
}
$imgBase = url('assets/manual/');

$audLabels = [
    'all' => 'ทุกคน', 'user' => 'เจ้าหน้าที่', 'inspector' => 'ผู้ตรวจสอบประจำปี', 'officer' => 'เจ้าหน้าที่พัสดุ', 'admin' => 'ผู้ดูแลระบบ',
];

function manual_blocks(array $blocks, $imgBase, &$fig)
{
    $h = '';
    foreach ($blocks as $b) {
        switch ($b[0]) {
            case 'p': $h .= '<p>' . e($b[1]) . '</p>'; break;
            case 'h3': $h .= '<h4>' . e($b[1]) . '</h4>'; break;
            case 'steps':
                $h .= '<ol class="m-steps">';
                foreach ($b[1] as $s) $h .= '<li>' . e($s) . '</li>';
                $h .= '</ol>';
                break;
            case 'list':
                $h .= '<ul class="m-list">';
                foreach ($b[1] as $s) $h .= '<li>' . e($s) . '</li>';
                $h .= '</ul>';
                break;
            case 'img':
                $fig++;
                $h .= '<figure class="m-fig"><img src="' . e($imgBase . $b[1]) . '" alt="' . e($b[2]) . '" loading="lazy"><figcaption>ภาพที่ ' . $fig . ' ' . e($b[2]) . '</figcaption></figure>';
                break;
            case 'note': case 'tip': case 'warn':
                $lbl = ['note' => 'หมายเหตุ', 'tip' => 'คำแนะนำ', 'warn' => 'ข้อควรระวัง'][$b[0]];
                $h .= '<div class="m-box m-' . $b[0] . '"><b>' . $lbl . '</b> ' . e($b[1]) . '</div>';
                break;
            case 'table':
                $h .= '<div class="table-wrap m-table"><table><thead><tr>';
                foreach ($b[1] as $th) $h .= '<th>' . e($th) . '</th>';
                $h .= '</tr></thead><tbody>';
                foreach ($b[2] as $row) {
                    $h .= '<tr>';
                    foreach ($row as $td) $h .= '<td>' . e($td) . '</td>';
                    $h .= '</tr>';
                }
                $h .= '</tbody></table></div>';
                break;
        }
    }
    return $h;
}

// ---------------------------------------------------------------------
// โหมดพิมพ์ (สร้าง PDF)
// ---------------------------------------------------------------------
if ($print) {
    $toc = json_decode((string) get('toc'), true) ?: [];
    ?>
<!DOCTYPE html>
<html lang="th">
<head>
<meta charset="UTF-8">
<title><?= e($M['title'] . ' ' . $M['subtitle']) ?></title>
<link rel="stylesheet" href="<?= e(url('assets/css/app.css?v=' . APP_VERSION)) ?>">
<link rel="stylesheet" href="<?= e(url('assets/css/manual.css?v=' . APP_VERSION)) ?>">
</head>
<body class="m-print">
<?php if ($print === 'front'): ?>
    <section class="m-cover">
        <div class="m-cover-band"></div>
        <img class="m-cover-logo" src="<?= e(logo_url()) ?>" alt="">
        <div class="m-cover-kicker">คู่มือการใช้งาน</div>
        <h1><?= preg_replace('/และ/u', '<br>และ', e(app_name()), 1) ?></h1>
        <div class="m-cover-en"><?= e(app_name_en()) ?></div>
        <div class="m-cover-rule"></div>
        <div class="m-cover-roles">สำหรับ ผู้ดูแลระบบ · เจ้าหน้าที่พัสดุ · ผู้ตรวจสอบพัสดุประจำปี · เจ้าหน้าที่</div>
        <div class="m-cover-org"><?= e(agency_name()) ?></div>
        <div class="m-cover-ver">เวอร์ชัน <?= e($M['version']) ?> · <?= e(thai_date_full(date('Y-m-d'))) ?></div>
    </section>
    <section class="m-page m-preface">
        <h2 class="m-front-title">คำนำ</h2>
        <?php foreach ($M['preface'] as $p): ?><p class="m-indent"><?= e($p) ?></p><?php endforeach; ?>
        <p class="m-sign"><?= e(agency_name() ?: 'ผู้จัดทำ') ?><br><?= e(thai_date_full(date('Y-m-d'))) ?></p>
    </section>
    <section class="m-page m-toc">
        <h2 class="m-front-title">สารบัญ</h2>
        <?php foreach ($M['chapters'] as $ci => $ch): ?>
            <div class="m-toc-ch"><span><?= $ch['id'] === 'app' ? e($ch['title']) : 'บทที่ ' . ($ci + 1) . ' ' . e($ch['title']) ?></span><span class="m-dots"></span><span><?= e($toc[$ch['id']] ?? '') ?></span></div>
            <?php foreach ($ch['sections'] as $si => $sec): ?>
                <div class="m-toc-sec"><span><?= $ch['id'] === 'app' ? '' : ($ci + 1) . '.' . ($si + 1) . ' ' ?><?= e($sec['title']) ?></span><span class="m-dots"></span><span><?= e($toc[$sec['id']] ?? '') ?></span></div>
            <?php endforeach; ?>
        <?php endforeach; ?>
    </section>
<?php else: $fig = 0; ?>
    <?php foreach ($M['chapters'] as $ci => $ch): ?>
        <section class="m-chapter">
            <div class="m-ch-head">
                <div class="m-ch-no"><?= $ch['id'] === 'app' ? 'ภาคผนวก' : 'บทที่ ' . ($ci + 1) ?></div>
                <h2><?= e($ch['title']) ?><span class="m-mark">§<?= e($ch['id']) ?>§</span></h2>
                <?php if ($ch['audience'] !== 'all'): ?><div class="m-aud">ผู้ใช้งาน: <?= e($audLabels[$ch['audience']]) ?></div><?php endif; ?>
            </div>
            <?php foreach ($ch['sections'] as $si => $sec): ?>
                <h3 class="m-sec"><?= $ch['id'] === 'app' ? '' : ($ci + 1) . '.' . ($si + 1) . ' ' ?><?= e($sec['title']) ?><span class="m-mark">§<?= e($sec['id']) ?>§</span></h3>
                <?= manual_blocks($sec['blocks'], $imgBase, $fig) ?>
            <?php endforeach; ?>
        </section>
    <?php endforeach; ?>
<?php endif; ?>
</body>
</html>
    <?php
    exit;
}

// ---------------------------------------------------------------------
// อ่านในระบบ
// ---------------------------------------------------------------------
$filter = isset($audLabels[get('for')]) ? get('for') : 'all';
$pdf = is_file(APP_ROOT . '/assets/manual/manual.pdf');
$docx = is_file(APP_ROOT . '/assets/manual/manual.docx');
page_header('คู่มือการใช้งาน', 'manual');
$fig = 0;
?>
<link rel="stylesheet" href="<?= e(url('assets/css/manual.css?v=' . APP_VERSION)) ?>">
<div class="page-actions">
    <?php if ($pdf): ?><a class="btn btn-primary" href="<?= e(url('assets/manual/manual.pdf')) ?>" target="_blank" rel="noopener"><?= icon('download') ?> ดาวน์โหลด PDF</a><?php endif; ?>
    <?php if ($docx): ?><a class="btn" href="<?= e(url('assets/manual/manual.docx')) ?>"><?= icon('file') ?> ดาวน์โหลด Word</a><?php endif; ?>
    <span class="spacer"></span>
    <label class="small">แสดงเฉพาะ
        <select data-manual-filter style="width:auto;display:inline-block;margin-left:6px">
            <?php foreach ($audLabels as $k => $v): ?><option value="<?= e($k) ?>" <?= $filter === $k ? 'selected' : '' ?>><?= e($k === 'all' ? 'ทุกบท' : $v) ?></option><?php endforeach; ?>
        </select>
    </label>
</div>
<div class="m-wrap">
    <aside class="m-nav card">
        <b>สารบัญ</b>
        <?php foreach ($M['chapters'] as $ci => $ch): if ($filter !== 'all' && !in_array($ch['audience'], ['all', $filter], true)) continue; ?>
            <a class="m-nav-ch" href="#<?= e($ch['id']) ?>"><?= $ch['id'] === 'app' ? '' : ($ci + 1) . '. ' ?><?= e($ch['title']) ?></a>
            <?php foreach ($ch['sections'] as $si => $sec): ?>
                <a class="m-nav-sec" href="#<?= e($sec['id']) ?>"><?= e($sec['title']) ?></a>
            <?php endforeach; ?>
        <?php endforeach; ?>
    </aside>
    <div class="m-content">
        <?php foreach ($M['chapters'] as $ci => $ch): if ($filter !== 'all' && !in_array($ch['audience'], ['all', $filter], true)) continue; ?>
            <section class="card m-chapter-web" id="<?= e($ch['id']) ?>">
                <div class="m-ch-head">
                    <div class="m-ch-no"><?= $ch['id'] === 'app' ? 'ภาคผนวก' : 'บทที่ ' . ($ci + 1) ?></div>
                    <h2><?= e($ch['title']) ?></h2>
                    <?php if ($ch['audience'] !== 'all'): ?><div class="m-aud">ผู้ใช้งาน: <?= e($audLabels[$ch['audience']]) ?></div><?php endif; ?>
                </div>
                <?php foreach ($ch['sections'] as $si => $sec): ?>
                    <h3 class="m-sec" id="<?= e($sec['id']) ?>"><?= $ch['id'] === 'app' ? '' : ($ci + 1) . '.' . ($si + 1) . ' ' ?><?= e($sec['title']) ?></h3>
                    <?= manual_blocks($sec['blocks'], $imgBase, $fig) ?>
                <?php endforeach; ?>
            </section>
        <?php endforeach; ?>
    </div>
</div>
<?php page_footer();
