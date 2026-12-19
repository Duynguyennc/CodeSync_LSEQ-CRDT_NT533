<?php
/**
 * Cac ham tro giup toan cuc (Escaping XSS, URL, dinh dang thoi gian, Base64Url)
 */

function e(?string $str): string
{
    return htmlspecialchars((string)$str, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function url(string $path = ''): string
{
    $clean = '/' . ltrim($path, '/');
    if ($clean === '/') {
        return (BASE_PATH === '' ? '/' : BASE_PATH . '/');
    }
    return BASE_PATH . $clean;
}

function asset(string $path): string
{
    $clean = ltrim($path, '/');
    $assetUrl = url('assets/' . $clean);
    if (defined('PUBLIC_PATH')) {
        $diskPath = PUBLIC_PATH . DIRECTORY_SEPARATOR . 'assets' . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $clean);
        if (is_file($diskPath)) {
            $mtime = @filemtime($diskPath);
            if ($mtime !== false) {
                $assetUrl .= '?v=' . $mtime;
            }
        }
    }
    return $assetUrl;
}

function fullUrl(string $path = ''): string
{
    $clean = '/' . ltrim($path, '/');
    if ($clean === '/') {
        return APP_URL . '/';
    }
    return APP_URL . $clean;
}

function old(string $key, string $default = ''): string
{
    return isset($_SESSION['_old'][$key]) ? (string)$_SESSION['_old'][$key] : $default;
}

function setOldInput(array $data): void
{
    $_SESSION['_old'] = $data;
}

function clearOldInput(): void
{
    unset($_SESSION['_old']);
}

function formatDate(?string $datetime, string $format = 'd/m/Y H:i'): string
{
    if (empty($datetime)) {
        return '-';
    }
    try {
        $dt = new DateTime($datetime);
        return $dt->format($format);
    } catch (Exception $ex) {
        return $datetime;
    }
}

function base64UrlEncode(string $data): string
{
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}

function base64UrlDecode(string $data): string
{
    $remainder = strlen($data) % 4;
    if ($remainder) {
        $data .= str_repeat('=', 4 - $remainder);
    }
    $decoded = base64_decode(strtr($data, '-_', '+/'), true);
    return $decoded === false ? '' : $decoded;
}

function currentPath(): string
{
    $uri = $_SERVER['REQUEST_URI'] ?? '/';
    $path = parse_url($uri, PHP_URL_PATH) ?: '/';
    if (BASE_PATH !== '' && str_starts_with($path, BASE_PATH)) {
        $path = substr($path, strlen(BASE_PATH)) ?: '/';
    }
    return '/' . trim($path, '/');
}

function isSafeRelativeRedirect(string $path): bool
{
    if ($path === '' || !str_starts_with($path, '/') || str_starts_with($path, '//')) {
        return false;
    }
    return !preg_match('/[\r\n\\\\]/', $path);
}

function paginate(int $total, int $page, int $perPage = 12): array
{
    $perPage = max(1, $perPage);
    $total = max(0, $total);
    $totalPages = max(1, (int)ceil($total / $perPage));
    $page = max(1, min($page, $totalPages));
    $offset = ($page - 1) * $perPage;

    return [
        'total' => $total,
        'per_page' => $perPage,
        'page' => $page,
        'total_pages' => $totalPages,
        'offset' => $offset,
    ];
}

function renderPagination(array $meta, string $path, array $queryParams = []): string
{
    $totalPages = (int)($meta['total_pages'] ?? 1);
    $currentPage = (int)($meta['page'] ?? 1);
    if ($totalPages <= 1) {
        return '';
    }

    $filteredParams = [];
    foreach ($queryParams as $k => $v) {
        if ($v !== null && $v !== '') {
            $filteredParams[$k] = $v;
        }
    }

    $buildHref = static function (int $targetPage) use ($path, $filteredParams): string {
        $params = array_merge($filteredParams, ['page' => $targetPage]);
        return url($path) . '?' . http_build_query($params);
    };

    $html = '<nav aria-label="Phân trang"><ul class="pagination pagination-sm justify-content-center mb-0">';
    $prevDisabled = $currentPage <= 1 ? ' disabled' : '';
    $html .= '<li class="page-item' . $prevDisabled . '"><a class="page-link" href="' . e($buildHref(max(1, $currentPage - 1))) . '">&laquo;</a></li>';

    $start = max(1, $currentPage - 2);
    $end = min($totalPages, $currentPage + 2);
    if ($start > 1) {
        $html .= '<li class="page-item"><a class="page-link" href="' . e($buildHref(1)) . '">1</a></li>';
        if ($start > 2) {
            $html .= '<li class="page-item disabled"><span class="page-link">&hellip;</span></li>';
        }
    }
    for ($p = $start; $p <= $end; $p++) {
        $active = $p === $currentPage ? ' active' : '';
        $html .= '<li class="page-item' . $active . '"><a class="page-link" href="' . e($buildHref($p)) . '">' . $p . '</a></li>';
    }
    if ($end < $totalPages) {
        if ($end < $totalPages - 1) {
            $html .= '<li class="page-item disabled"><span class="page-link">&hellip;</span></li>';
        }
        $html .= '<li class="page-item"><a class="page-link" href="' . e($buildHref($totalPages)) . '">' . $totalPages . '</a></li>';
    }

    $nextDisabled = $currentPage >= $totalPages ? ' disabled' : '';
    $html .= '<li class="page-item' . $nextDisabled . '"><a class="page-link" href="' . e($buildHref(min($totalPages, $currentPage + 1))) . '">&raquo;</a></li>';
    $html .= '</ul></nav>';

    return $html;
}
