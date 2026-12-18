<?php
/**
 * การเชื่อมต่อฐานข้อมูล — รองรับ MySQL/MariaDB (XAMPP) และ PostgreSQL (Neon)
 * + ปรับโครงสร้างตารางที่จำเป็น (เพิ่มเท่านั้น ไม่ลบข้อมูลเดิม)
 */

define('SCHEMA_VERSION', 3);

/** 'mysql' หรือ 'pgsql' */
function db_driver()
{
    static $d = null;
    if ($d === null) {
        // ลำดับ: env DB_DRIVER → ค่า driver ใน config → อัตโนมัติ (มี DATABASE_URL/POSTGRES_URL หรือ url ของ Neon = pgsql, ไม่มี = mysql)
        $d = (string) (env_val('DB_DRIVER') ?: env_val('DB_CONNECTION') ?: ($GLOBALS['config']['driver'] ?? ''));
        if ($d === '' || $d === 'auto') {
            $d = (pg_url() !== '' || !empty($GLOBALS['config']['pgsql']['host']) || env_val('PGHOST')) ? 'pgsql' : 'mysql';
        }
    }
    return in_array($d, ['pgsql', 'postgres', 'neon'], true) ? 'pgsql' : 'mysql';
}

/** Connection string ของ Neon จาก env หรือ config */
function pg_url()
{
    static $url = null;
    if ($url !== null) return $url;
    $isPg = function ($v) { return is_string($v) && preg_match('#^postgres(ql)?://#i', $v); };
    foreach (['DATABASE_URL', 'POSTGRES_URL', 'NEON_DATABASE_URL', 'DATABASE_URL_UNPOOLED', 'POSTGRES_URL_NON_POOLING', 'POSTGRES_PRISMA_URL'] as $k) {
        if ($isPg(env_val($k))) return $url = env_val($k);
    }
    // Vercel Storage อาจตั้งชื่อแบบมี prefix เช่น STORAGE_DATABASE_URL, PARCEL_POSTGRES_URL
    foreach (env_db_names() as $k) {
        if (preg_match('/(DATABASE_URL|POSTGRES_URL)$/i', $k) && $isPg(env_val($k))) return $url = env_val($k);
    }
    return $url = (string) ($GLOBALS['config']['pgsql']['url'] ?? '');
}

/** ค่าการเชื่อมต่อจากตัวแปรแยก (DB_HOST/DB_NAME/... แบบระบบเดิม หรือ PGHOST/PGUSER/... ของ Neon) */
function db_env_overrides($driver)
{
    $o = [];
    $map = $driver === 'pgsql'
        ? ['host' => ['PGHOST', 'DB_HOST'], 'port' => ['PGPORT', 'DB_PORT'], 'name' => ['PGDATABASE', 'DB_NAME'], 'user' => ['PGUSER', 'DB_USER'], 'pass' => ['PGPASSWORD', 'DB_PASS'], 'sslmode' => ['PGSSLMODE', 'DB_SSLMODE']]
        : ['host' => ['DB_HOST'], 'port' => ['DB_PORT'], 'name' => ['DB_NAME'], 'user' => ['DB_USER'], 'pass' => ['DB_PASS']];
    foreach ($map as $field => $keys) {
        foreach ($keys as $k) {
            $v = env_val($k);
            if ($v !== null) { $o[$field] = $v; break; }
        }
    }
    return $o;
}

function is_pg()
{
    return db_driver() === 'pgsql';
}

/**
 * แปลง SQL บางส่วนให้ใช้ได้กับ PostgreSQL
 * (โค้ดในระบบเขียนให้ใช้ได้ทั้งสองแบบอยู่แล้ว ส่วนนี้จัดการเฉพาะ LIKE และ INTERVAL)
 */
function sql_translate($sql)
{
    if (!is_pg()) return $sql;
    $sql = preg_replace('/\bLIKE\b/', 'ILIKE', $sql);
    $sql = preg_replace('/INTERVAL\s+(\d+)\s+(MINUTE|HOUR|DAY|MONTH|YEAR)\b/i', "INTERVAL '\\1 \\2'", $sql);
    return $sql;
}

/** รวมข้อความหลายแถวเป็นข้อความเดียว (GROUP_CONCAT / string_agg) */
function sql_group_concat($expr, $orderBy = null, $sep = ', ')
{
    $q = "'" . str_replace("'", "''", $sep) . "'";
    if (is_pg()) {
        return "string_agg($expr, $q" . ($orderBy ? " ORDER BY $orderBy" : '') . ')';
    }
    return "GROUP_CONCAT($expr" . ($orderBy ? " ORDER BY $orderBy" : '') . " SEPARATOR $q)";
}

class AppPDO extends PDO
{
    #[\ReturnTypeWillChange]
    public function prepare($statement, $options = [])
    {
        return parent::prepare(sql_translate($statement), $options);
    }

    #[\ReturnTypeWillChange]
    public function query($statement, $mode = null, ...$args)
    {
        $sql = sql_translate($statement);
        return $mode === null ? parent::query($sql) : parent::query($sql, $mode, ...$args);
    }

    #[\ReturnTypeWillChange]
    public function exec($statement)
    {
        return parent::exec(sql_translate($statement));
    }
}

/** สร้างการเชื่อมต่อจากค่าตั้ง (ใช้ซ้ำในสคริปต์ย้ายข้อมูล) */
function db_connect($driver, array $c)
{
    $opts = [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ];
    if ($driver === 'pgsql') {
        if (!extension_loaded('pdo_pgsql')) {
            throw new RuntimeException('PHP ยังไม่ได้เปิด extension pdo_pgsql (แก้ php.ini: เอาเครื่องหมาย ; หน้า extension=pdo_pgsql ออก แล้วเปิด Apache ใหม่)');
        }
        $url = pg_url();
        if ($url !== '') {
            $u = parse_url($url);
            parse_str($u['query'] ?? '', $qs);
            $c['host'] = $u['host'] ?? '';
            $c['port'] = $u['port'] ?? 5432;
            $c['name'] = ltrim($u['path'] ?? '', '/');
            $c['user'] = urldecode($u['user'] ?? '');
            $c['pass'] = urldecode($u['pass'] ?? '');
            $c['sslmode'] = $qs['sslmode'] ?? ($c['sslmode'] ?? 'require');
        }
        $dsn = sprintf('pgsql:host=%s;port=%d;dbname=%s;sslmode=%s', $c['host'], (int) ($c['port'] ?? 5432), $c['name'], $c['sslmode'] ?? 'require');
        // Neon: ระบุ endpoint ให้ libpq รุ่นเก่าที่ไม่รองรับ SNI
        $pgopt = '-c TimeZone=Asia/Bangkok';
        if (!empty($c['host']) && preg_match('/^(ep-[a-z0-9-]+?)(-pooler)?\./', $c['host'], $m)) {
            $pgopt = 'endpoint=' . $m[1] . ' ' . $pgopt;
        }
        $dsn .= ";options='" . $pgopt . "'";
        $pdo = new AppPDO($dsn, $c['user'], $c['pass'], $opts);
        return $pdo;
    }
    $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $c['host'], (int) ($c['port'] ?? 3306), $c['name']);
    $pdo = new AppPDO($dsn, $c['user'], $c['pass'], $opts);
    $pdo->exec("SET time_zone = '+07:00'");
    return $pdo;
}

function db()
{
    static $pdo = null;
    if ($pdo) return $pdo;
    $cfg = $GLOBALS['config'];
    try {
        $pdo = db_connect(db_driver(), array_merge(is_pg() ? ($cfg['pgsql'] ?? []) : $cfg['db'], db_env_overrides(db_driver())));
    } catch (Throwable $e) {
        error_log('[parcel2] DB connect failed: ' . $e->getMessage());
        http_response_code(503);
        if (env_val('VERCEL')) {
            $hint = is_pg()
                ? 'เชื่อมต่อ Neon ไม่สำเร็จ กรุณาตรวจสอบค่า <code>DATABASE_URL</code> ใน Vercel › Settings › Environment Variables แล้ว Redeploy'
                : 'ไม่พบค่า <code>DATABASE_URL</code> บน Vercel กรุณาตั้งค่า Connection string ของ Neon ใน Vercel › Settings › Environment Variables แล้ว Redeploy';
            $names = env_db_names();
            $hint .= '<br><small style="color:#64748b">ตัวแปรที่เกี่ยวกับฐานข้อมูลที่ระบบมองเห็น: ' . ($names ? e(implode(', ', $names)) : 'ไม่มีเลย') . '</small>';
        } else {
            $hint = is_pg()
                ? 'กรุณาตรวจสอบค่า Neon (<code>DATABASE_URL</code> หรือ pgsql url ใน <code>config.local.php</code>) การเชื่อมต่ออินเทอร์เน็ต และว่า PHP เปิด extension <code>pdo_pgsql</code> แล้ว'
                : 'กรุณาตรวจสอบว่าเปิด MySQL ใน XAMPP แล้ว ฐานข้อมูล <code>' . e($cfg['db']['name'] ?? '') . '</code> มีอยู่จริง และค่าใน <code>config.php</code> / <code>config.local.php</code> ถูกต้อง';
        }
        // แสดงเฉพาะรหัสข้อผิดพลาด (ไม่มีรหัสผ่าน) เพื่อช่วยหาสาเหตุ
        $code = preg_match('/SQLSTATE\[[^\]]+\](?: \[\d+\])?/', $e->getMessage(), $mm) ? $mm[0] : get_class($e);
        if ($e instanceof RuntimeException && strpos($e->getMessage(), 'pdo_pgsql') !== false) $hint = e($e->getMessage());
        $hint .= '<br><small style="color:#64748b">รหัส: ' . e($code) . '</small>';
        echo '<!DOCTYPE html><html lang="th"><head><meta charset="UTF-8"><title>เชื่อมต่อฐานข้อมูลไม่ได้</title></head>'
            . '<body style="font-family:Tahoma,sans-serif;background:#f5f7fa;display:grid;place-items:center;min-height:100vh;margin:0">'
            . '<div style="background:#fff;border:1px solid #dbe2ec;border-top:3px solid #b8963e;border-radius:8px;padding:24px 28px;max-width:520px">'
            . '<h2 style="color:#0b2a5b;margin-top:0">เชื่อมต่อฐานข้อมูลไม่ได้ (' . (is_pg() ? 'Neon / PostgreSQL' : 'MySQL') . ')</h2>'
            . '<p>' . $hint . '</p>'
            . (!empty($cfg['debug']) ? '<pre style="white-space:pre-wrap">' . htmlspecialchars($e->getMessage()) . '</pre>' : '')
            . '</div></body></html>';
        exit;
    }
    return $pdo;
}

function table_columns(PDO $pdo, $table)
{
    try {
        if (is_pg()) {
            $st = $pdo->prepare("SELECT column_name FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = ?");
            $st->execute([$table]);
            $cols = $st->fetchAll(PDO::FETCH_COLUMN);
            return $cols ?: null;
        }
        return $pdo->query("SHOW COLUMNS FROM `$table`")->fetchAll(PDO::FETCH_COLUMN);
    } catch (Throwable $e) {
        return null; // ไม่มีตาราง หรือ ตารางเสีย
    }
}

function run_migrations(PDO $pdo)
{
    try {
        $v = (int) $pdo->query("SELECT v FROM app_meta WHERE k = 'schema_version'")->fetchColumn();
        if ($v >= SCHEMA_VERSION) return;
    } catch (Throwable $e) {
        // ยังไม่มีตาราง app_meta
    }
    if (is_pg()) {
        run_migrations_pg($pdo);
    } else {
        run_migrations_mysql($pdo);
    }
}

/** คอลัมน์ที่เพิ่มในเวอร์ชัน 2 (เอกสารจัดซื้อจัดจ้าง / ค่าตั้งเอกสาร) — ชนิดข้อมูลเขียนให้ใช้ได้ทั้งสองฐานข้อมูล */
function schema_v2_columns()
{
    return [
        'procurements' => [
            'spec_detail' => 'TEXT', 'budget_source' => 'VARCHAR(255)', 'reference_price' => 'DECIMAL(15,2)', 'reference_source' => 'VARCHAR(255)',
            'due_date' => 'DATE', 'warranty' => 'VARCHAR(255)', 'penalty_rate' => 'VARCHAR(100)', 'vendor_address' => 'TEXT',
            'vendor_tax_id' => 'VARCHAR(20)', 'vendor_phone' => 'VARCHAR(50)', 'po_no' => 'VARCHAR(50)', 'po_date' => 'DATE',
            'approve_date' => 'DATE', 'invoice_date' => 'DATE', 'inspect_date' => 'DATE', 'inspector2_id' => 'INT', 'inspector3_id' => 'INT',
            'chief_id' => 'INT', 'is_sme' => 'SMALLINT DEFAULT 0', 'is_local_made' => 'SMALLINT DEFAULT 1',
        ],
        'procurement_items' => ['unit' => 'VARCHAR(50)', 'spec' => 'TEXT'],
        'system_settings' => [
            'doc_font' => 'VARCHAR(50)', 'doc_unit' => 'VARCHAR(255)', 'finance_unit' => 'VARCHAR(255)', 'agency_address' => 'TEXT',
            'agency_phone' => 'VARCHAR(100)', 'doc_prefix' => 'VARCHAR(50)', 'approver_title' => 'VARCHAR(255)', 'chief_title' => 'VARCHAR(255)',
            'delegation_text' => 'TEXT', 'budget_default' => 'VARCHAR(255)',
        ],
    ];
}

function run_migrations_pg(PDO $pdo)
{
    // ฐานข้อมูลว่าง: สร้างโครงสร้างทั้งหมดจากไฟล์ schema
    if (table_columns($pdo, 'users') === null) {
        $sql = file_get_contents(APP_ROOT . '/database/schema_pgsql.sql');
        $pdo->exec($sql);
    }
    foreach (schema_v2_columns() as $table => $cols) {
        foreach ($cols as $col => $def) {
            try {
                $pdo->exec("ALTER TABLE $table ADD COLUMN IF NOT EXISTS $col " . str_replace('DECIMAL', 'NUMERIC', $def));
            } catch (Throwable $e) {
                error_log('[parcel2] pg migration: ' . $e->getMessage());
            }
        }
    }
    $pdo->exec('CREATE TABLE IF NOT EXISTS app_sessions (id VARCHAR(128) PRIMARY KEY, data TEXT NOT NULL, updated_at INTEGER NOT NULL)');
    $pdo->exec("INSERT INTO system_settings (id) VALUES (1) ON CONFLICT (id) DO NOTHING");
    $pdo->exec("INSERT INTO app_meta (k, v) VALUES ('schema_version', '" . SCHEMA_VERSION . "') ON CONFLICT (k) DO UPDATE SET v = EXCLUDED.v");
}

function run_migrations_mysql(PDO $pdo)
{
    $safe = function ($sql) use ($pdo) {
        try {
            $pdo->exec($sql);
        } catch (Throwable $e) {
            error_log('[parcel2] migration skipped: ' . $e->getMessage());
        }
    };
    $addCol = function ($table, $col, $def) use ($pdo, $safe) {
        $cols = table_columns($pdo, $table);
        if (is_array($cols) && !in_array($col, $cols, true)) {
            $safe("ALTER TABLE `$table` ADD COLUMN `$col` $def");
        }
    };

    $safe("CREATE TABLE IF NOT EXISTS app_sessions (id VARCHAR(128) NOT NULL PRIMARY KEY, data MEDIUMTEXT NOT NULL, updated_at INT NOT NULL, KEY idx_updated (updated_at)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $safe("CREATE TABLE IF NOT EXISTS app_meta (
        k VARCHAR(50) NOT NULL PRIMARY KEY,
        v TEXT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // บันทึกการเข้าสู่ระบบ (ใช้ป้องกันการเดารหัสผ่าน)
    $safe("CREATE TABLE IF NOT EXISTS login_attempts (
        id INT AUTO_INCREMENT PRIMARY KEY,
        username VARCHAR(100) NOT NULL,
        ip_address VARCHAR(45) NOT NULL,
        success TINYINT(1) NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_user_time (username, created_at),
        KEY idx_ip_time (ip_address, created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // คำขอซ่อม/ซื้อ (สร้างใหม่ถ้ายังไม่มี)
    $safe("CREATE TABLE IF NOT EXISTS service_requests (
        id INT AUTO_INCREMENT PRIMARY KEY,
        user_id INT NOT NULL,
        request_type ENUM('repair','purchase') NOT NULL,
        asset_id INT DEFAULT NULL,
        asset_name VARCHAR(255) DEFAULT NULL,
        asset_description TEXT DEFAULT NULL,
        details TEXT DEFAULT NULL,
        asset_volume INT DEFAULT NULL,
        type_asset INT DEFAULT NULL,
        details_buy TEXT DEFAULT NULL,
        status VARCHAR(50) DEFAULT 'pending',
        admin_note TEXT DEFAULT NULL,
        result_images TEXT DEFAULT NULL,
        reporter_name VARCHAR(255) DEFAULT NULL,
        file_path VARCHAR(255) DEFAULT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        KEY user_id (user_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $addCol('service_requests', 'admin_note', 'TEXT DEFAULT NULL');
    $addCol('service_requests', 'result_images', 'TEXT DEFAULT NULL');
    $addCol('service_requests', 'reporter_name', 'VARCHAR(255) DEFAULT NULL');

    $safe("CREATE TABLE IF NOT EXISTS inspection_reports (
        id INT AUTO_INCREMENT PRIMARY KEY,
        project_id INT NOT NULL,
        user_id INT NOT NULL,
        file_path VARCHAR(255) NOT NULL,
        comment TEXT DEFAULT NULL,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        KEY project_id (project_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // Telegram (คอลัมน์เดียวกับระบบเดิม)
    $addCol('system_settings', 'agency_name', "VARCHAR(255) DEFAULT 'ชื่อหน่วยงานของคุณ'");
    $addCol('system_settings', 'telegram_bot_token', 'VARCHAR(255) DEFAULT NULL');
    $addCol('system_settings', 'telegram_bot_username', 'VARCHAR(100) DEFAULT NULL');
    $addCol('system_settings', 'telegram_enabled', 'TINYINT(1) DEFAULT 0');
    $addCol('system_settings', 'telegram_admin_chat_ids', 'TEXT DEFAULT NULL');
    $addCol('users', 'position', 'VARCHAR(100) DEFAULT NULL');
    $addCol('users', 'position_level', 'VARCHAR(100) DEFAULT NULL');
    $addCol('users', 'telegram_chat_id', 'VARCHAR(64) DEFAULT NULL');
    $addCol('users', 'telegram_notify_service', 'TINYINT(1) DEFAULT 1');
    $addCol('users', 'telegram_notify_committee', 'TINYINT(1) DEFAULT 1');
    $addCol('users', 'telegram_notify_transfer', 'TINYINT(1) DEFAULT 1');
    $addCol('assets', 'image', 'VARCHAR(255) DEFAULT NULL');

    // เวอร์ชัน 2: ข้อมูลสำหรับเอกสารจัดซื้อจัดจ้าง
    foreach (schema_v2_columns() as $table => $cols) {
        foreach ($cols as $col => $def) {
            $addCol($table, $col, str_replace('SMALLINT', 'TINYINT(1)', $def) . (strpos($def, 'DEFAULT') === false ? ' DEFAULT NULL' : ''));
        }
    }

    try {
        if ((int) $pdo->query('SELECT COUNT(*) FROM system_settings WHERE id = 1')->fetchColumn() === 0) {
            $pdo->exec("INSERT INTO system_settings (id) VALUES (1)");
        }
    } catch (Throwable $e) {
        error_log('[parcel2] system_settings: ' . $e->getMessage());
    }

    $safe("REPLACE INTO app_meta (k, v) VALUES ('schema_version', '" . SCHEMA_VERSION . "')");
}
