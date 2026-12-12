<?php
/**
 * CodeSync PHP Core Smoke Tests (CLI)
 * Chay bang: php tests/php_smoke_test.php
 */

require_once dirname(__DIR__) . '/config/config.php';
require_once APP_PATH . '/Core/Helpers.php';
require_once APP_PATH . '/Core/Jwt.php';
require_once APP_PATH . '/Core/Router.php';

// 1. Helpers: XSS escaping & safe redirect
assert(e('<script>alert(1)</script>') === '&lt;script&gt;alert(1)&lt;/script&gt;');
assert(isSafeRelativeRedirect('/dashboard') === true);
assert(isSafeRelativeRedirect('/rooms/lseq-crdt-01?tab=1') === true);
assert(isSafeRelativeRedirect('//evil.example/phish') === false);
assert(isSafeRelativeRedirect('https://evil.example') === false);
assert(isSafeRelativeRedirect("/foo\r\nLocation: http://evil") === false);

// 2. Pagination helper
$meta = paginate(37, 2, 12);
assert($meta['total_pages'] === 4);
assert($meta['page'] === 2);
assert($meta['offset'] === 12);
$clamped = paginate(10, 99, 12);
assert($clamped['page'] === 1);
assert(renderPagination($clamped, 'explore') === '');
$html = renderPagination($meta, 'explore', ['q' => 'python']);
assert(str_contains($html, 'page=3') && str_contains($html, 'q=python'));

// 3. JWT HS256 encode/decode & expiration
$secret = 'unit_test_secret_2026';
$token = Jwt::encode([
    'sub' => 'user_2',
    'room_code' => 'lseq-crdt-01',
    'permission' => 'editor',
], $secret, 120);

$decoded = Jwt::decode($token, $secret);
assert(is_array($decoded));
assert($decoded['sub'] === 'user_2');
assert($decoded['room_code'] === 'lseq-crdt-01');
assert(Jwt::decode($token, 'wrong_secret') === null);

$expired = Jwt::encode(['sub' => 'user_2'], $secret, -10);
assert(Jwt::decode($expired, $secret) === null);

echo "[OK] All PHP core smoke tests passed!\n";
