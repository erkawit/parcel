<?php
/** อ่านค่า environment (Vercel/Apache/.env) */
if (!function_exists('env_val')) {
function env_val($key, $default = null)
{
    foreach ([$_ENV, $_SERVER] as $src) {
        if (isset($src[$key]) && is_string($src[$key]) && $src[$key] !== '') return $src[$key];
    }
    $v = getenv($key);
    return ($v !== false && $v !== '') ? $v : $default;
}
}

/** โหลดไฟล์ .env / .env.local (ถ้ามี) — ไฟล์เหล่านี้ไม่ถูกนำขึ้น git และถูกปิดไม่ให้เปิดผ่านเว็บ */
foreach ([APP_ROOT . '/.env', APP_ROOT . '/.env.local'] as $envFile) {
    if (!is_file($envFile)) continue;
    foreach ((array) @file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#' || strpos($line, '=') === false) continue;
        list($k, $v) = array_map('trim', explode('=', $line, 2));
        if (strlen($v) >= 2 && ($v[0] === '"' || $v[0] === "'") && substr($v, -1) === $v[0]) $v = substr($v, 1, -1);
        if ($k !== '' && env_val($k) === null) { $_ENV[$k] = $v; @putenv($k . '=' . $v); }
    }
}

