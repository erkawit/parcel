<?php
/**
 * ย้ายข้อมูลจาก MySQL (XAMPP) ไปยัง Neon (PostgreSQL)
 *
 * วิธีใช้ (เปิด Command Prompt ในโฟลเดอร์ parcel2):
 *   Windows : C:\xampp\php\php.exe tools\migrate_to_neon.php
 *   macOS   : /Applications/XAMPP/bin/php tools/migrate_to_neon.php
 *
 * ตัวเลือก
 *   --from-dump=ไฟล์.sql   อ่านข้อมูลจากไฟล์สำรอง (phpMyAdmin export) แทนการต่อ MySQL โดยตรง
 *   --force                ลบข้อมูลเดิมใน Neon ก่อนนำเข้า (ใช้เมื่อต้องการย้ายซ้ำ)
 *
 * ต้องตั้งค่าทั้ง 'db' (MySQL ต้นทาง) และ 'pgsql' (Neon ปลายทาง) ใน config.php ก่อน
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('ใช้งานผ่าน Command Line เท่านั้น');
}

define('APP_ROOT', dirname(__DIR__));
require_once APP_ROOT . '/inc/env.php';
$GLOBALS['config'] = require APP_ROOT . '/config.php';
// ค่าเฉพาะเครื่อง/รหัสผ่านจริง ให้ใส่ใน config.local.php (ไม่ถูกนำขึ้น git)
if (is_file(APP_ROOT . '/config.local.php')) {
    $GLOBALS['config'] = array_replace_recursive($GLOBALS['config'], (array) require APP_ROOT . '/config.local.php');
}
$GLOBALS['config']['driver'] = 'pgsql';
require APP_ROOT . '/inc/db.php';

$opts = getopt('', ['from-dump:', 'force']);
$force = isset($opts['force']);
require APP_ROOT . '/inc/importer.php';

function out($s) { fwrite(STDOUT, $s . PHP_EOL); }

out('เชื่อมต่อ Neon ...');
$pg = db_connect('pgsql', array_merge($GLOBALS['config']['pgsql'] ?? [], db_env_overrides('pgsql')));
run_migrations_pg($pg);
$existing = (int) $pg->query('SELECT COUNT(*) FROM users')->fetchColumn();
if ($existing > 0 && !$force) {
    out("Neon มีข้อมูลผู้ใช้อยู่แล้ว $existing รายการ — หยุดเพื่อป้องกันข้อมูลซ้ำ (ใช้ --force เพื่อลบข้อมูลใน Neon แล้วนำเข้าใหม่)");
    exit(1);
}

if (!empty($opts['from-dump'])) {
    $file = $opts['from-dump'];
    if (!is_file($file)) { out("ไม่พบไฟล์ $file"); exit(1); }
    out("อ่านไฟล์สำรอง $file ...");
    $dump = parse_mysql_dump(import_read_file($file));
    $source = function ($t) use ($dump) { return isset($dump[$t]) ? $dump[$t] : []; };
} else {
    out('เชื่อมต่อ MySQL ต้นทาง ...');
    $my = db_connect('mysql', $GLOBALS['config']['db']);
    $source = function ($t) use ($my) {
        try { return $my->query("SELECT * FROM `$t`")->fetchAll(); } catch (Throwable $e) { return []; }
    };
}

$r = import_into_pg($pg, $source, true, function ($m) { out('  ✓ ' . $m); });
foreach ($r['errors'] as $e) out('    ข้าม: ' . $e);
out("เสร็จสิ้น — ย้ายข้อมูลทั้งหมด {$r['total']} แถว");
out("ขั้นต่อไป: แก้ config.local.php ให้ 'driver' => 'pgsql' แล้วเปิดระบบตามปกติ");
