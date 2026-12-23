<?php
/**
 * Front Controller & Route Registration - CodeSync MVC
 */
require_once dirname(__DIR__) . '/config/config.php';

spl_autoload_register(function (string $class): void {
    $dirs = [
        APP_PATH . DIRECTORY_SEPARATOR . 'Core',
        APP_PATH . DIRECTORY_SEPARATOR . 'Models',
        APP_PATH . DIRECTORY_SEPARATOR . 'Controllers',
    ];
    foreach ($dirs as $dir) {
        $file = $dir . DIRECTORY_SEPARATOR . $class . '.php';
        if (file_exists($file)) {
            require_once $file;
            return;
        }
    }
});

require_once APP_PATH . DIRECTORY_SEPARATOR . 'Core' . DIRECTORY_SEPARATOR . 'Helpers.php';

Auth::startSession();

$router = new Router();

// Public & Home
$router->get('/', [HomeController::class, 'index']);
$router->get('/explore', [HomeController::class, 'explore']);

// Auth
$router->get('/login', [AuthController::class, 'showLogin']);
$router->post('/login', [AuthController::class, 'login']);
$router->get('/register', [AuthController::class, 'showRegister']);
$router->post('/register', [AuthController::class, 'register']);
$router->post('/logout', [AuthController::class, 'logout']);
$router->get('/forgot-password', [AuthController::class, 'showForgot']);
$router->post('/forgot-password', [AuthController::class, 'sendReset']);
$router->get('/reset-password', [AuthController::class, 'showReset']);
$router->post('/reset-password', [AuthController::class, 'doReset']);

// Dashboard & Profile
$router->get('/dashboard', [DashboardController::class, 'index']);
$router->get('/profile', [ProfileController::class, 'index']);
$router->post('/profile/update', [ProfileController::class, 'updateInfo']);
$router->post('/profile/password', [ProfileController::class, 'updatePassword']);

// Rooms & Collaboration
$router->post('/rooms/create', [RoomController::class, 'create']);
$router->post('/rooms/join', [RoomController::class, 'joinByCode']);
$router->get('/rooms/{code}', [RoomController::class, 'editor']);
$router->get('/rooms/{code}/print', [RoomController::class, 'printView']);
$router->get('/rooms/{code}/settings', [RoomController::class, 'settings']);
$router->post('/rooms/{code}/update', [RoomController::class, 'update']);
$router->post('/rooms/{code}/delete', [RoomController::class, 'delete']);
$router->post('/rooms/{code}/invite', [RoomController::class, 'invite']);
$router->post('/rooms/{code}/invitations/{id}/delete', [RoomController::class, 'deleteInvitation']);
$router->get('/invitations/accept', [RoomController::class, 'acceptInvitation']);
$router->post('/invitations/{id}/decline', [RoomController::class, 'declineInvitation']);

// AJAX / JSON API
$router->get('/api/rooms/search', [ApiController::class, 'searchRooms']);
$router->get('/api/users/search', [ApiController::class, 'searchUsers']);
$router->get('/api/rooms/{code}/ws-token', [ApiController::class, 'issueWsToken']);
$router->get('/api/rooms/{code}/files', [ApiController::class, 'listFiles']);
$router->post('/api/rooms/{code}/files', [ApiController::class, 'createFileNode']);
$router->post('/api/rooms/{code}/files/import-folder', [ApiController::class, 'importFolder']);
$router->get('/api/rooms/{code}/files/{id}', [ApiController::class, 'getFile']);
$router->post('/api/rooms/{code}/files/{id}/save', [ApiController::class, 'saveFileContent']);
$router->post('/api/rooms/{code}/files/{id}/rename', [ApiController::class, 'renameFileNode']);
$router->post('/api/rooms/{code}/files/{id}/delete', [ApiController::class, 'deleteFileNode']);
$router->post('/api/rooms/{code}/run', [ApiController::class, 'runCode']);
$router->post('/api/rooms/{code}/ai-assist', [ApiController::class, 'aiAssist']);
$router->get('/api/rooms/{code}/snapshots', [ApiController::class, 'listSnapshots']);
$router->post('/api/rooms/{code}/snapshots', [ApiController::class, 'saveSnapshot']);
$router->get('/api/snapshots/{id}', [ApiController::class, 'getSnapshot']);
$router->post('/api/snapshots/{id}/delete', [ApiController::class, 'deleteSnapshot']);
$router->post('/api/rooms/{code}/members/update', [ApiController::class, 'updateMember']);
$router->get('/api/admin/users', [ApiController::class, 'adminSearchUsers']);
$router->get('/api/admin/rooms', [ApiController::class, 'adminSearchRooms']);

// Admin
$router->get('/admin', [AdminController::class, 'dashboard']);
$router->get('/admin/print-report', [AdminController::class, 'printReport']);
$router->get('/admin/benchmarks', [AdminController::class, 'benchmarks']);
$router->get('/admin/users', [AdminController::class, 'users']);
$router->post('/admin/users/create', [AdminController::class, 'createUser']);
$router->post('/admin/users/{id}/toggle', [AdminController::class, 'toggleUserStatus']);
$router->post('/admin/users/{id}/role', [AdminController::class, 'updateUserRole']);
$router->post('/admin/users/{id}/delete', [AdminController::class, 'deleteUser']);
$router->get('/admin/rooms', [AdminController::class, 'rooms']);
$router->post('/admin/rooms/{id}/toggle', [AdminController::class, 'toggleRoomStatus']);
$router->post('/admin/rooms/{id}/delete', [AdminController::class, 'deleteRoom']);
$router->get('/admin/languages', [AdminController::class, 'languages']);
$router->post('/admin/languages/create', [AdminController::class, 'createLanguage']);
$router->post('/admin/languages/{id}/update', [AdminController::class, 'updateLanguage']);
$router->post('/admin/languages/{id}/delete', [AdminController::class, 'deleteLanguage']);
$router->get('/admin/mail-logs', [AdminController::class, 'mailLogs']);
$router->get('/admin/mail-logs/{id}', [AdminController::class, 'viewMailLog']);

try {
    $router->dispatch($_SERVER['REQUEST_METHOD'] ?? 'GET', currentPath());
} catch (PDOException $e) {
    http_response_code(500);
    echo '<div style="font-family:Segoe UI,sans-serif;max-width:680px;margin:60px auto;padding:28px;border:1px solid #fecaca;background:#fef2f2;border-radius:12px;">'
        . '<h3 style="color:#991b1b;margin-top:0;">Chưa kết nối được Cơ sở dữ liệu MySQL</h3>'
        . '<p>Hệ thống không thể kết nối tới database <code>' . e(DB_NAME) . '</code> trên <code>' . e(DB_HOST . ':' . DB_PORT) . '</code>.</p>'
        . '<p><strong>Hướng dẫn khắc phục:</strong> Mở WampServer/XAMPP, bật dịch vụ MySQL và chạy lệnh <code>php database/setup_db.php</code> (hoặc import <code>database/schema.sql</code> trong phpMyAdmin).</p>'
        . '<pre style="background:#fff;padding:12px;border-radius:6px;overflow:auto;font-size:12px;">' . e($e->getMessage()) . '</pre>'
        . '</div>';
}
