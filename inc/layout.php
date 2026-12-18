<?php
/**
 * โครงหน้า: เมนูซ้ายสีน้ำเงิน + แถบบนสีขาว (แนวเดียวกับระบบ EPS)
 */

function nav_sections()
{
    $all = ['admin', 'supply_officer', 'department_head', 'director', 'user'];
    return [
        ['home', 'ภาพรวม', [
            ['index', 'index.php', 'home', 'แดชบอร์ด', $all],
            ['notifications', 'notifications.php', 'bell', 'การแจ้งเตือน', $all],
            ['manual', 'manual.php', 'file', 'คู่มือการใช้งาน', $all],
        ]],
        ['box', 'ครุภัณฑ์', [
            ['assets', 'assets.php', 'boxes', 'ทะเบียนครุภัณฑ์', ['admin', 'supply_officer', 'director', 'department_head']],
            ['my_assets', 'my_assets.php', 'box', 'ครุภัณฑ์ของฉัน', $all],
            ['transfer', 'transfer.php', 'swap', 'โอนย้ายครุภัณฑ์', $all],
            ['requests', 'requests.php', 'wrench', 'แจ้งซ่อม / ขอซื้อ', $all],
        ]],
        ['clipboard', 'งานพัสดุ', [
            ['procurement', 'procurement.php', 'cart', 'จัดซื้อ / จัดจ้าง', $all],
            ['inspection', 'inspection.php', 'clipboard', 'ตรวจสอบประจำปี', $all],
            ['committee', 'committee.php', 'users', 'คณะกรรมการตรวจสอบ', ['admin', 'supply_officer']],
        ]],
        ['shield', 'ผู้ดูแลระบบ', [
            ['users', 'users.php', 'user', 'ผู้ใช้งาน', ['admin']],
            ['master', 'master.php', 'tag', 'หมวดหมู่ / ที่ตั้ง', ['admin', 'supply_officer']],
            ['settings', 'settings.php', 'settings', 'ตั้งค่าระบบ', ['admin']],
            ['logs', 'logs.php', 'history', 'ประวัติการใช้งาน', ['admin']],
        ]],
    ];
}

function page_header($title, $active = '', $subtitle = null)
{
    $u = current_user();
    $role = $u['role'] ?? '';
    $flashes = take_flashes();
    $unread = $u ? unread_notification_count() : 0;
    $initial = $u ? mb_substr(trim($u['full_name']) ?: $u['username'], 0, 1) : '?';
    ?>
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="<?= e(csrf_token()) ?>">
    <title><?= e($title) ?> | <?= e(app_name()) ?></title>
    <?= favicon_tags() ?>
    <link rel="stylesheet" href="<?= e(url('assets/css/app.css?v=' . APP_VERSION)) ?>">
    <script src="<?= e(url('assets/js/app.js?v=' . APP_VERSION)) ?>" defer></script>
</head>
<body>
<div class="app">
    <aside class="sidebar" id="sidebar">
        <a class="brand" href="<?= e(url('')) ?>">
            <span id="brand-icon"><img src="<?= e(logo_url()) ?>" alt=""></span>
            <span class="brand-text">
                <b><?= e(app_name()) ?></b>
                <small><?= e(app_name_en()) ?></small>
            </span>
        </a>
        <?php if (agency_name()): ?><div class="brand-org"><?= e(agency_name()) ?></div><?php endif; ?>
        <nav>
            <?php foreach (nav_sections() as $sec):
                $links = array_filter($sec[2], function ($l) use ($role) { return in_array($role, $l[4], true); });
                if (!$links) continue; ?>
            <div class="nav-section">
                <div class="nav-head"><?= icon($sec[0]) ?><span><?= e($sec[1]) ?></span></div>
                <div class="nav-panel">
                    <?php foreach ($links as $l): ?>
                    <a class="nav-link<?= $active === $l[0] ? ' active' : '' ?>" href="<?= e(url($l[1])) ?>">
                        <?= icon($l[2]) ?><span><?= e($l[3]) ?></span>
                        <?php if ($l[0] === 'notifications' && $unread): ?><span class="nav-count"><?= $unread > 99 ? '99+' : $unread ?></span><?php endif; ?>
                    </a>
                    <?php endforeach; ?>
                </div>
            </div>
            <?php endforeach; ?>
            <div class="nav-section">
                <div class="nav-panel">
                    <a class="nav-link" href="<?= e(url('tracking/')) ?>" target="_blank" rel="noopener"><?= icon('external') ?><span>หน้าติดตามสถานะ (สาธารณะ)</span></a>
                </div>
            </div>
        </nav>
    </aside>
    <div class="sidebar-backdrop" data-close-sidebar></div>

    <div class="main">
        <header class="topbar">
            <button class="menu-btn" type="button" data-toggle-sidebar aria-label="เมนู"><?= icon('menu') ?></button>
            <div class="topbar-title">
                <small><?= e($subtitle ?: app_name()) ?></small>
                <h1><?= e($title) ?></h1>
            </div>
            <div class="topbar-right">
                <a class="bell" href="<?= e(url('notifications.php')) ?>" title="การแจ้งเตือน">
                    <?= icon('bell') ?><?php if ($unread): ?><span class="bell-dot"><?= $unread > 9 ? '9+' : $unread ?></span><?php endif; ?>
                </a>
                <span class="topbar-divider"></span>
                <?php if ($u): ?>
                <div class="user-menu" data-user-menu>
                    <button class="user-btn" type="button" data-user-btn aria-haspopup="true">
                        <span class="avatar"><?= e($initial) ?></span>
                        <span class="user-meta"><b><?= e($u['full_name']) ?></b><small><?= e(role_label($u['role'])) ?></small></span>
                        <span class="user-caret">▼</span>
                    </button>
                    <div class="user-drop">
                        <div class="user-drop-head"><b><?= e($u['full_name']) ?></b><small><?= e($u['username']) ?> · <?= e(role_label($u['role'])) ?></small></div>
                        <a class="dropdown-item" href="<?= e(url('profile.php')) ?>"><?= icon('user') ?> ข้อมูลส่วนตัว</a>
                        <a class="dropdown-item" href="<?= e(url('profile.php#password')) ?>"><?= icon('key') ?> เปลี่ยนรหัสผ่าน</a>
                        <form method="post" action="<?= e(url('logout.php')) ?>" data-confirm="ต้องการออกจากระบบใช่หรือไม่?" data-confirm-ok="ออกจากระบบ">
                            <?= csrf_field() ?>
                            <button class="dropdown-item dropdown-logout" type="submit"><?= icon('logout') ?> ออกจากระบบ</button>
                        </form>
                    </div>
                </div>
                <?php endif; ?>
            </div>
        </header>
        <main class="view">
            <?php foreach ($flashes as $f): ?>
            <div class="flash flash-<?= e($f['type']) ?>" role="status"><?= icon($f['type'] === 'success' ? 'check' : ($f['type'] === 'error' ? 'alert' : 'info')) ?><span><?= e($f['message']) ?></span><button type="button" class="flash-x" aria-label="ปิด">×</button></div>
            <?php endforeach; ?>
    <?php
}

function page_footer()
{
    ?>
        </main>
        <footer class="app-footer">
            <span><b><?= e(app_name()) ?></b><?= agency_name() ? ' · ' . e(agency_name()) : '' ?></span>
            <span>เวอร์ชัน <span class="ver"><?= e(APP_VERSION) ?></span></span>
        </footer>
    </div>
</div>
</body>
</html>
    <?php
}

/** หัวการ์ด */
function card_head($title, $right = '')
{
    return '<div class="card-head"><h3>' . e($title) . '</h3>' . $right . '</div>';
}
