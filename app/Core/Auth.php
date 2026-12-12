<?php
/**
 * Quan ly phien dang nhap Stateful Session + Cookie an toan (HttpOnly, SameSite, Strict Mode)
 * va CSRF Protection
 */
class Auth
{
    public static function startSession(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }

        $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (isset($_SERVER['SERVER_PORT']) && (int)$_SERVER['SERVER_PORT'] === 443);

        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');

        session_set_cookie_params([
            'lifetime' => 86400,
            'path' => '/',
            'domain' => '',
            'secure' => $isHttps,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);

        session_name('CODESYNC_SESSID');
        session_start();
    }

    public static function login(array $user): void
    {
        self::startSession();
        session_regenerate_id(true);
        $_SESSION['user'] = [
            'id' => (int)$user['id'],
            'role_id' => (int)$user['role_id'],
            'role_name' => $user['role_name'] ?? ((int)$user['role_id'] === 1 ? 'admin' : 'user'),
            'full_name' => $user['full_name'],
            'email' => $user['email'],
            'status' => $user['status'] ?? 'active',
        ];
    }

    public static function logout(): void
    {
        self::startSession();
        $_SESSION = [];

        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(
                session_name(),
                '',
                time() - 42000,
                $params['path'],
                $params['domain'],
                $params['secure'],
                $params['httponly']
            );
        }

        session_destroy();
    }

    public static function user(): ?array
    {
        return $_SESSION['user'] ?? null;
    }

    public static function id(): ?int
    {
        return isset($_SESSION['user']['id']) ? (int)$_SESSION['user']['id'] : null;
    }

    public static function check(): bool
    {
        return isset($_SESSION['user']['id']);
    }

    public static function isAdmin(): bool
    {
        return self::check() && (($_SESSION['user']['role_name'] ?? '') === 'admin');
    }

    public static function requireLogin(): void
    {
        if (!self::check()) {
            $_SESSION['_flashes'][] = [
                'type' => 'warning',
                'message' => 'Vui lòng đăng nhập để tiếp tục.',
            ];
            $next = $_SERVER['REQUEST_URI'] ?? '';
            $target = url('login') . ($next !== '' ? '?next=' . urlencode($next) : '');
            header('Location: ' . $target);
            exit;
        }
    }

    public static function requireAdmin(): void
    {
        self::requireLogin();
        if (!self::isAdmin()) {
            http_response_code(403);
            $_SESSION['_flashes'][] = [
                'type' => 'danger',
                'message' => 'Bạn không có quyền truy cập khu vực Quản trị.',
            ];
            header('Location: ' . url('dashboard'));
            exit;
        }
    }

    public static function csrfToken(): string
    {
        self::startSession();
        if (empty($_SESSION['_csrf_token'])) {
            $_SESSION['_csrf_token'] = bin2hex(random_bytes(32));
        }
        return $_SESSION['_csrf_token'];
    }

    public static function verifyCsrf(?string $token): bool
    {
        self::startSession();
        $sessionToken = $_SESSION['_csrf_token'] ?? '';
        if ($sessionToken === '' || $token === null || $token === '') {
            return false;
        }
        return hash_equals($sessionToken, $token);
    }
}
