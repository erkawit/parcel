<?php
/**
 * แจ้งเตือนผ่าน Telegram (ใช้ค่าตั้งเดียวกับระบบเดิม)
 */

function telegram_settings()
{
    return [
        'token'    => (string) settings('telegram_bot_token'),
        'username' => (string) settings('telegram_bot_username'),
        'enabled'  => (int) settings('telegram_enabled') === 1,
        'admins'   => (string) settings('telegram_admin_chat_ids'),
    ];
}

function telegram_api($token, $method, array $params = [])
{
    if ($token === '' || !preg_match('/^\d+:[A-Za-z0-9_-]{20,}$/', $token)) {
        return ['ok' => false, 'error' => 'Bot Token ไม่ถูกต้อง'];
    }
    $url = 'https://api.telegram.org/bot' . $token . '/' . $method;
    $verify = !isset($GLOBALS['config']['telegram_ssl_verify']) || $GLOBALS['config']['telegram_ssl_verify'];
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => http_build_query($params),
            CURLOPT_TIMEOUT        => 8,
            CURLOPT_SSL_VERIFYPEER => $verify,
            CURLOPT_SSL_VERIFYHOST => $verify ? 2 : 0,
        ]);
        $resp = curl_exec($ch);
        $err = curl_error($ch);
        curl_close($ch);
        if ($resp === false) return ['ok' => false, 'error' => 'เชื่อมต่อ Telegram ไม่ได้: ' . $err];
    } else {
        $ctx = stream_context_create([
            'http' => ['method' => 'POST', 'header' => "Content-Type: application/x-www-form-urlencoded\r\n", 'content' => http_build_query($params), 'timeout' => 8, 'ignore_errors' => true],
            'ssl'  => ['verify_peer' => $verify, 'verify_peer_name' => $verify],
        ]);
        $resp = @file_get_contents($url, false, $ctx);
        if ($resp === false) return ['ok' => false, 'error' => 'เชื่อมต่อ Telegram ไม่ได้'];
    }
    $json = json_decode($resp, true);
    if (!is_array($json) || empty($json['ok'])) {
        return ['ok' => false, 'error' => $json['description'] ?? 'Telegram ตอบกลับผิดพลาด'];
    }
    return ['ok' => true, 'data' => $json['result'] ?? []];
}

function telegram_send($chatId, $text)
{
    $cfg = telegram_settings();
    if (!$cfg['enabled'] || $cfg['token'] === '' || !$chatId) {
        return ['ok' => false, 'error' => 'ยังไม่ได้เปิดใช้งาน Telegram'];
    }
    return telegram_api($cfg['token'], 'sendMessage', [
        'chat_id' => $chatId,
        'text' => $text,
        'parse_mode' => 'HTML',
        'disable_web_page_preview' => 'true',
    ]);
}

/** ส่งถึงผู้ใช้ ตามประเภทที่ผู้ใช้เลือกรับ: service | committee | transfer */
function telegram_notify_user($userId, $category, $text)
{
    try {
        $st = db()->prepare('SELECT telegram_chat_id, telegram_notify_service, telegram_notify_committee, telegram_notify_transfer FROM users WHERE id = ?');
        $st->execute([(int) $userId]);
        $row = $st->fetch();
        if (!$row || empty($row['telegram_chat_id'])) return ['ok' => false];
        $flag = 'telegram_notify_' . $category;
        if (array_key_exists($flag, $row) && (int) $row[$flag] === 0) return ['ok' => false];
        return telegram_send($row['telegram_chat_id'], $text);
    } catch (Throwable $e) {
        error_log('[parcel2] telegram: ' . $e->getMessage());
        return ['ok' => false];
    }
}

function telegram_notify_admins($text)
{
    $ids = preg_split('/[\s,;]+/', telegram_settings()['admins'], -1, PREG_SPLIT_NO_EMPTY);
    $sent = 0;
    foreach ($ids as $cid) {
        $r = telegram_send($cid, $text);
        if (!empty($r['ok'])) $sent++;
    }
    return $sent;
}

/** escape ข้อความสำหรับ Telegram HTML */
function tg($s)
{
    return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
}
