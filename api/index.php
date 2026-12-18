<?php
/**
 * Front controller สำหรับ Vercel (vercel-php)
 * ส่งทุกคำขอไปยังไฟล์ .php ของระบบ โดยไม่อนุญาตไฟล์ภายใน (inc, tools, database, config ฯลฯ)
 */
$root = realpath(__DIR__ . '/..');
$uri  = parse_url(isset($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : '/', PHP_URL_PATH);
$rel  = trim(rawurldecode((string) $uri), '/');

if ($rel === '') {
    $rel = 'index.php';
} elseif (is_dir($root . '/' . $rel)) {
    $rel .= '/index.php';
} elseif (substr($rel, -4) !== '.php' && is_file($root . '/' . $rel . '.php')) {
    $rel .= '.php';
}

$deny = '#^(inc|tools|database|storage|templates|uploads|vendor|api)(/|$)|^config|^\.|/\.#i';
$target = realpath($root . '/' . $rel);
if (
    preg_match($deny, $rel) || strpos($rel, "\0") !== false || !$target || !is_file($target)
    || strpos($target, $root . DIRECTORY_SEPARATOR) !== 0 || strtolower(substr($target, -4)) !== '.php'
) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo '404 Not Found';
    exit;
}

$_SERVER['SCRIPT_NAME'] = '/' . str_replace('\\', '/', $rel);
$_SERVER['PHP_SELF'] = $_SERVER['SCRIPT_NAME'];
$_SERVER['SCRIPT_FILENAME'] = $target;
chdir(dirname($target));
require $target;
