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

// ตารางเรียงตามลำดับความสัมพันธ์ (ตารางแม่ก่อนตารางลูก)
$tables = [
    'users', 'asset_categories', 'assets', 'authen_font_name', 'authen_l_position', 'authen_part', 'authen_position', 'type_volume',
    'committee_orders', 'committee_members', 'inspection_projects', 'inspection_groups', 'inspection_group_members', 'inspection_items',
    'inspection_reports', 'procurements', 'procurement_items', 'service_requests', 'system_settings', 'transfer_requests',
    'notifications', 'activity_logs',
];

function out($s) { fwrite(STDOUT, $s . PHP_EOL); }

// ---------- ปลายทาง: Neon ----------
out('เชื่อมต่อ Neon ...');
$pg = db_connect('pgsql', $GLOBALS['config']['pgsql'] ?? []);
run_migrations_pg($pg);
out('  ✓ โครงสร้างตารางพร้อมแล้ว');

$existing = (int) $pg->query('SELECT COUNT(*) FROM users')->fetchColumn();
if ($existing > 0 && !$force) {
    out("Neon มีข้อมูลผู้ใช้อยู่แล้ว $existing รายการ — หยุดเพื่อป้องกันข้อมูลซ้ำ (ใช้ --force เพื่อลบข้อมูลใน Neon แล้วนำเข้าใหม่)");
    exit(1);
}
if ($force) {
    $pg->exec('TRUNCATE ' . implode(', ', array_reverse($tables)) . ' RESTART IDENTITY CASCADE');
    out('  ✓ ล้างข้อมูลเดิมใน Neon แล้ว');
}

// ---------- ต้นทาง ----------
$source = null;   // function($table): iterable of rows
if (!empty($opts['from-dump'])) {
    $file = $opts['from-dump'];
    if (!is_file($file)) { out("ไม่พบไฟล์ $file"); exit(1); }
    out("อ่านไฟล์สำรอง $file ...");
    $dump = parse_mysql_dump(file_get_contents($file));
    $source = function ($t) use ($dump) { return $dump[$t] ?? []; };
} else {
    out('เชื่อมต่อ MySQL ต้นทาง ...');
    $my = db_connect('mysql', $GLOBALS['config']['db']);
    $source = function ($t) use ($my) {
        try {
            return $my->query("SELECT * FROM `$t`")->fetchAll();
        } catch (Throwable $e) {
            return [];
        }
    };
}

// ---------- คัดลอกข้อมูล ----------
$total = 0;
foreach ($tables as $t) {
    $rows = $source($t);
    $cols = table_columns($pg, $t) ?: [];
    if (!$rows) { out(sprintf('  - %-26s 0', $t)); continue; }
    if ($t === 'system_settings') $pg->exec('DELETE FROM system_settings');

    $useCols = array_values(array_intersect(array_keys($rows[0]), $cols));
    $sql = 'INSERT INTO ' . $t . ' (' . implode(', ', $useCols) . ') VALUES (' . implode(', ', array_fill(0, count($useCols), '?')) . ')';
    $ins = $pg->prepare($sql);
    $ok = 0;
    $skip = 0;
    $pg->beginTransaction();
    foreach ($rows as $r) {
        $vals = [];
        foreach ($useCols as $c) {
            $v = $r[$c] ?? null;
            if (is_string($v) && (strpos($v, '0000-00-00') === 0)) $v = null;
            $vals[] = $v;
        }
        $pg->exec('SAVEPOINT r');
        try {
            $ins->execute($vals);
            $pg->exec('RELEASE SAVEPOINT r');
            $ok++;
        } catch (Throwable $e) {
            $pg->exec('ROLLBACK TO SAVEPOINT r');
            $skip++;
            if ($skip <= 3) out("    ข้ามแถว id=" . ($r['id'] ?? '?') . ': ' . strtok($e->getMessage(), "\n"));
        }
    }
    $pg->commit();
    if (in_array('id', $cols, true) && $t !== 'system_settings') {
        $pg->exec("SELECT setval(pg_get_serial_sequence('$t', 'id'), COALESCE((SELECT MAX(id) FROM $t), 0) + 1, false)");
    }
    $total += $ok;
    out(sprintf('  ✓ %-26s %d%s', $t, $ok, $skip ? " (ข้าม $skip)" : ''));
}
out("เสร็จสิ้น — ย้ายข้อมูลทั้งหมด $total แถว");
out("ขั้นต่อไป: แก้ config.php ให้ 'driver' => 'pgsql' แล้วเปิดระบบตามปกติ");

/**
 * อ่านคำสั่ง INSERT จากไฟล์ที่ export จาก phpMyAdmin / mysqldump
 * คืนค่า [ตาราง => [แถว => [คอลัมน์ => ค่า]]]
 */
function parse_mysql_dump($sql)
{
    $result = [];
    $len = strlen($sql);
    $pos = 0;
    while (preg_match('/INSERT INTO `([^`]+)` \(([^)]*)\) VALUES\s*/', $sql, $m, PREG_OFFSET_CAPTURE, $pos)) {
        $table = $m[1][0];
        $cols = array_map(function ($c) { return trim($c, " `"); }, explode(',', $m[2][0]));
        $i = $m[0][1] + strlen($m[0][0]);
        // อ่านแต่ละ ( ... ) จนเจอ ;
        while ($i < $len) {
            while ($i < $len && ctype_space($sql[$i])) $i++;
            if ($sql[$i] === ';') { $i++; break; }
            if ($sql[$i] === ',') { $i++; continue; }
            if ($sql[$i] !== '(') break;
            $i++;
            $vals = [];
            while ($i < $len) {
                while (ctype_space($sql[$i])) $i++;
                $ch = $sql[$i];
                if ($ch === "'") {
                    $i++;
                    $buf = '';
                    while ($i < $len) {
                        $c = $sql[$i];
                        if ($c === '\\') {
                            $n = $sql[$i + 1];
                            $map = ['n' => "\n", 'r' => "\r", 't' => "\t", '0' => "\0", 'Z' => "\x1a"];
                            $buf .= $map[$n] ?? $n;
                            $i += 2;
                            continue;
                        }
                        if ($c === "'") {
                            if (($sql[$i + 1] ?? '') === "'") { $buf .= "'"; $i += 2; continue; }
                            $i++;
                            break;
                        }
                        $buf .= $c;
                        $i++;
                    }
                    $vals[] = $buf;
                } else {
                    $start = $i;
                    while ($i < $len && $sql[$i] !== ',' && $sql[$i] !== ')') $i++;
                    $raw = trim(substr($sql, $start, $i - $start));
                    $vals[] = strtoupper($raw) === 'NULL' ? null : $raw;
                }
                while (ctype_space($sql[$i])) $i++;
                if ($sql[$i] === ',') { $i++; continue; }
                if ($sql[$i] === ')') { $i++; break; }
            }
            if (count($vals) === count($cols)) {
                $result[$table][] = array_combine($cols, $vals);
            }
        }
        $pos = $i;
    }
    return $result;
}
