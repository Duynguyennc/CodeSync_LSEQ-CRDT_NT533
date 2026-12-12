<?php
/**
 * CodeSync - Cau hinh he thong chinh
 */

define('APP_NAME', 'CodeSync');
define('ROOT_PATH', dirname(__DIR__));
define('APP_PATH', ROOT_PATH . DIRECTORY_SEPARATOR . 'app');
define('PUBLIC_PATH', ROOT_PATH . DIRECTORY_SEPARATOR . 'public');
define('STORAGE_PATH', ROOT_PATH . DIRECTORY_SEPARATOR . 'storage');

// Tu dong nhan dien APP_URL (ho tro ca php -S 127.0.0.1:8000 va Apache WAMP virtual host/subfolder)
if (!defined('APP_URL')) {
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $host = $_SERVER['HTTP_HOST'] ?? '127.0.0.1:8000';
    $scriptName = $_SERVER['SCRIPT_NAME'] ?? '';
    $baseDir = str_replace('\\', '/', dirname($scriptName));
    if ($baseDir === '/' || $baseDir === '.') {
        $baseDir = '';
    }
    define('APP_URL', rtrim($scheme . '://' . $host . $baseDir, '/'));
}

if (!defined('BASE_PATH')) {
    $scriptName = $_SERVER['SCRIPT_NAME'] ?? '';
    $baseDir = str_replace('\\', '/', dirname($scriptName));
    if ($baseDir === '/' || $baseDir === '.') {
        $baseDir = '';
    }
    define('BASE_PATH', rtrim($baseDir, '/'));
}

// Cau hinh MySQL (WAMP / XAMPP mac dinh)
define('DB_HOST', getenv('DB_HOST') ?: '127.0.0.1');
define('DB_PORT', (int)(getenv('DB_PORT') ?: 3306));
define('DB_NAME', getenv('DB_NAME') ?: 'codesync_db');
define('DB_USER', getenv('DB_USER') ?: 'root');
define('DB_PASS', getenv('DB_PASS') !== false ? getenv('DB_PASS') : '');
define('DB_CHARSET', 'utf8mb4');

// Bao mat JWT (HS256) dung chung giua PHP App va Node.js WebSocket Relay
define('JWT_SECRET', getenv('JWT_SECRET') ?: 'codesync_is207_super_secret_key_change_in_prod_2026');
define('JWT_TTL', 3600);

// WebSocket Relay Server (tu dong bam theo HTTP_HOST de ho tro ca localhost lan mang LAN/Wi-Fi)
$envRelayWsUrl = getenv('RELAY_WS_URL');
if ($envRelayWsUrl !== false && $envRelayWsUrl !== '') {
    define('RELAY_WS_URL', $envRelayWsUrl);
} else {
    $wsScheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'wss' : 'ws';
    $httpHost = $_SERVER['HTTP_HOST'] ?? '127.0.0.1';
    $wsHost = parse_url('http://' . $httpHost, PHP_URL_HOST) ?: '127.0.0.1';
    $relayPort = (int)(getenv('RELAY_PORT') ?: 8765);
    define('RELAY_WS_URL', "{$wsScheme}://{$wsHost}:{$relayPort}/ws");
}
define('RELAY_HTTP_URL', getenv('RELAY_HTTP_URL') ?: 'http://127.0.0.1:8765');

// Cau hinh Mailer ('log' luu ra storage/mail_logs de test offline; 'smtp' gui qua Gmail SMTP)
define('MAIL_MODE', getenv('MAIL_MODE') ?: 'log');
define('SMTP_HOST', getenv('SMTP_HOST') ?: 'smtp.gmail.com');
define('SMTP_PORT', (int)(getenv('SMTP_PORT') ?: 587));
define('SMTP_USER', getenv('SMTP_USER') ?: '');
define('SMTP_PASS', getenv('SMTP_PASS') ?: '');
define('MAIL_FROM', getenv('MAIL_FROM') ?: 'noreply@codesync.local');
define('MAIL_FROM_NAME', 'CodeSync Platform');

date_default_timezone_set('Asia/Ho_Chi_Minh');
