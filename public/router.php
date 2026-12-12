<?php
/**
 * Router cho PHP Built-in Server: php -S 127.0.0.1:8000 -t public public/router.php
 */
$uriPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$fullPath = __DIR__ . str_replace('/', DIRECTORY_SEPARATOR, $uriPath);

if ($uriPath !== '/' && is_file($fullPath)) {
    return false;
}

require_once __DIR__ . '/index.php';
