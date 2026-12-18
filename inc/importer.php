<?php
/**
 * นำเข้าข้อมูลจากไฟล์ SQL ของ MySQL (phpMyAdmin / mysqldump / Navicat) หรือจาก MySQL โดยตรง
 * ไปยังฐานข้อมูลปัจจุบัน (ใช้กับ Neon/PostgreSQL)
 */

/** ตารางเรียงตามลำดับความสัมพันธ์ (ตารางแม่ก่อนตารางลูก) */
function import_tables()
{
    return [
        'users', 'asset_categories', 'assets', 'authen_font_name', 'authen_l_position', 'authen_part', 'authen_position', 'type_volume',
        'committee_orders', 'committee_members', 'inspection_projects', 'inspection_groups', 'inspection_group_members', 'inspection_items',
        'inspection_reports', 'procurements', 'procurement_items', 'service_requests', 'system_settings', 'transfer_requests',
        'notifications', 'activity_logs',
    ];
}

/** อ่านไฟล์ (.sql หรือ .sql.gz) */
function import_read_file($path)
{
    $data = (string) file_get_contents($path);
    if (substr($data, 0, 2) === "\x1f\x8b") {
        $d = @gzdecode($data);
        if ($d === false) throw new RuntimeException('ไฟล์ .gz เสียหาย');
        $data = $d;
    }
    if (substr($data, 0, 3) === "\xEF\xBB\xBF") $data = substr($data, 3);
    return $data;
}

/**
 * แยกข้อมูลจากคำสั่ง INSERT — รองรับทั้งแบบมีรายชื่อคอลัมน์ (phpMyAdmin)
 * และแบบไม่มี (Navicat: INSERT INTO `t` VALUES (...)) โดยอ่านลำดับคอลัมน์จาก CREATE TABLE
 * คืนค่า [ตาราง => [แถว => [คอลัมน์ => ค่า]]]
 */
function parse_mysql_dump($sql)
{
    // ลำดับคอลัมน์จาก CREATE TABLE
    $schema = [];
    if (preg_match_all('/CREATE TABLE\s+`([^`]+)`\s*\((.*?)\)\s*ENGINE/s', $sql, $mm, PREG_SET_ORDER)) {
        foreach ($mm as $m) {
            preg_match_all('/^\s*`([^`]+)`\s+\w/m', $m[2], $cm);
            $schema[$m[1]] = $cm[1];
        }
    }

    $result = [];
    $len = strlen($sql);
    $pos = 0;
    while (preg_match('/INSERT INTO\s+`([^`]+)`\s*(?:\(([^)]*)\)\s*)?VALUES\s*/i', $sql, $m, PREG_OFFSET_CAPTURE, $pos)) {
        $table = $m[1][0];
        if (isset($m[2]) && $m[2][1] >= 0 && trim($m[2][0]) !== '') {
            $cols = array_map(function ($c) { return trim($c, " `\r\n\t"); }, explode(',', $m[2][0]));
        } else {
            $cols = $schema[$table] ?? [];
        }
        $i = $m[0][1] + strlen($m[0][0]);
        while ($i < $len) {
            while ($i < $len && ctype_space($sql[$i])) $i++;
            if ($i >= $len) break;
            if ($sql[$i] === ';') { $i++; break; }
            if ($sql[$i] === ',') { $i++; continue; }
            if ($sql[$i] !== '(') break;
            $i++;
            $vals = [];
            while ($i < $len) {
                while ($i < $len && ctype_space($sql[$i])) $i++;
                $ch = $sql[$i];
                if ($ch === "'") {
                    $i++;
                    $buf = '';
                    while ($i < $len) {
                        $c = $sql[$i];
                        if ($c === '\\') {
                            $n = $sql[$i + 1];
                            $map = ['n' => "\n", 'r' => "\r", 't' => "\t", '0' => "\0", 'Z' => "\x1a"];
                            $buf .= isset($map[$n]) ? $map[$n] : $n;
                            $i += 2;
                            continue;
                        }
                        if ($c === "'") {
                            if (($i + 1 < $len) && $sql[$i + 1] === "'") { $buf .= "'"; $i += 2; continue; }
                            $i++;
                            break;
                        }
                        // อ่านทีละช่วงเพื่อความเร็ว
                        $next = strcspn($sql, "\\'", $i);
                        $buf .= substr($sql, $i, $next);
                        $i += $next;
                    }
                    $vals[] = $buf;
                } else {
                    $start = $i;
                    while ($i < $len && $sql[$i] !== ',' && $sql[$i] !== ')') $i++;
                    $raw = trim(substr($sql, $start, $i - $start));
                    $vals[] = strtoupper($raw) === 'NULL' ? null : $raw;
                }
                while ($i < $len && ctype_space($sql[$i])) $i++;
                if ($sql[$i] === ',') { $i++; continue; }
                if ($sql[$i] === ')') { $i++; break; }
            }
            if ($cols && count($vals) === count($cols)) {
                $result[$table][] = array_combine($cols, $vals);
            }
        }
        $pos = $i;
    }
    return $result;
}

/**
 * คัดลอกข้อมูลลงฐานข้อมูลปลายทาง (PostgreSQL)
 * @param callable $source function($table): array of rows
 * @param callable|null $log function($message)
 * @return array ['total' => n, 'tables' => [t => [ok, skip]], 'errors' => [...]]
 */
function import_into_pg(PDO $pg, callable $source, $truncate, $log = null)
{
    $log = $log ?: function () {};
    $tables = import_tables();
    run_migrations_pg($pg);

    if ($truncate) {
        $pg->exec('TRUNCATE ' . implode(', ', array_reverse($tables)) . ' RESTART IDENTITY CASCADE');
        $log('ล้างข้อมูลเดิมแล้ว');
    }

    $report = ['total' => 0, 'tables' => [], 'errors' => []];
    foreach ($tables as $t) {
        $rows = $source($t);
        $cols = table_columns($pg, $t) ?: [];
        if (!$rows || !$cols) { $report['tables'][$t] = [0, 0]; continue; }
        if ($t === 'system_settings') $pg->exec('DELETE FROM system_settings');

        $useCols = array_values(array_intersect(array_keys($rows[0]), $cols));
        $one = '(' . implode(', ', array_fill(0, count($useCols), '?')) . ')';
        $head = 'INSERT INTO ' . $t . ' (' . implode(', ', $useCols) . ') VALUES ';
        $clean = function ($r) use ($useCols) {
            $vals = [];
            foreach ($useCols as $c) {
                $v = array_key_exists($c, $r) ? $r[$c] : null;
                if (is_string($v) && strpos($v, '0000-00-00') === 0) $v = null;
                $vals[] = $v;
            }
            return $vals;
        };

        $ok = 0;
        $skip = 0;
        // ใส่ทีละชุด (เร็ว) ถ้าชุดไหนผิดพลาดจึงใส่ทีละแถวเพื่อข้ามเฉพาะแถวที่มีปัญหา
        $batchSize = max(1, min(200, (int) floor(30000 / max(1, count($useCols)))));
        foreach (array_chunk($rows, $batchSize) as $chunk) {
            $params = [];
            foreach ($chunk as $r) foreach ($clean($r) as $v) $params[] = $v;
            $pg->beginTransaction();
            try {
                $pg->prepare($head . implode(', ', array_fill(0, count($chunk), $one)))->execute($params);
                $pg->commit();
                $ok += count($chunk);
                continue;
            } catch (Throwable $e) {
                $pg->rollBack();
            }
            $ins = $pg->prepare($head . $one);
            $pg->beginTransaction();
            foreach ($chunk as $r) {
                $pg->exec('SAVEPOINT r');
                try {
                    $ins->execute($clean($r));
                    $pg->exec('RELEASE SAVEPOINT r');
                    $ok++;
                } catch (Throwable $e) {
                    $pg->exec('ROLLBACK TO SAVEPOINT r');
                    $skip++;
                    if (count($report['errors']) < 20) {
                        $report['errors'][] = $t . ' id=' . (isset($r['id']) ? $r['id'] : '?') . ': ' . strtok($e->getMessage(), "\n");
                    }
                }
            }
            $pg->commit();
        }
        if (in_array('id', $cols, true) && $t !== 'system_settings') {
            $pg->exec("SELECT setval(pg_get_serial_sequence('$t', 'id'), COALESCE((SELECT MAX(id) FROM $t), 0) + 1, false)");
        }
        $report['tables'][$t] = [$ok, $skip];
        $report['total'] += $ok;
        $log(sprintf('%-26s %d%s', $t, $ok, $skip ? " (ข้าม $skip)" : ''));
    }
    // เพิ่มแถวตั้งค่าเริ่มต้นถ้าไฟล์ไม่มี
    $pg->exec("INSERT INTO system_settings (id) VALUES (1) ON CONFLICT (id) DO NOTHING");
    return $report;
}
