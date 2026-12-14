<?php
/**
 * AdminController: Khu vuc Quan tri (Dashboard Chart.js, CRUD User/Room/Language, Mail Logs, In bao cao)
 */
class AdminController extends Controller
{
    private function checkRelayHealth(): array
    {
        $ctx = stream_context_create([
            'http' => ['timeout' => 1.0, 'ignore_errors' => true],
        ]);
        $raw = @file_get_contents(RELAY_HTTP_URL . '/health', false, $ctx);
        if ($raw === false) {
            return ['online' => false, 'active_rooms' => 0, 'total_connections' => 0];
        }
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            return ['online' => false, 'active_rooms' => 0, 'total_connections' => 0];
        }
        return [
            'online' => ($data['status'] ?? '') === 'ok',
            'active_rooms' => (int)($data['active_rooms'] ?? 0),
            'total_connections' => (int)($data['total_connections'] ?? 0),
            'uptime_sec' => (int)($data['uptime_sec'] ?? 0),
        ];
    }

    public function dashboard(): void
    {
        Auth::requireAdmin();
        $roomModel = new Room();
        $stats = $roomModel->getStatsForAdmin();
        $relayHealth = $this->checkRelayHealth();

        $this->view('admin/dashboard', [
            'pageTitle' => 'Tổng quan Quản trị — CodeSync',
            'stats' => $stats,
            'relayHealth' => $relayHealth,
        ], 'admin');
    }
    public function benchmarks(): void
{
    Auth::requireAdmin();

    $files = [
        'Online · 2 client · 1 thao tác mỗi lượt' => 'online-summary.json',
        'Offline rồi kết nối lại · 2 client · 2 thao tác mỗi lượt' => 'offline-summary.json',
    ];
    foreach (glob(STORAGE_PATH . '/benchmarks/matrix-*.json') ?: [] as $path) {
    $file = basename($path);
    if (!preg_match('/^matrix-(local|lan|iphone-wifi|iphone-cell)-(online|offline)-(\d+)-(\d+)ms\.json$/', $file, $m)) {
        continue;
    }

    $network = match ($m[1]) {
        'local' => 'Cùng máy',
        'lan' => 'Qua LAN',
        'iphone-wifi' => 'Windows ↔ iPhone qua Wi-Fi',
        'iphone-cell' => 'Windows qua Wi-Fi ↔ iPhone qua 4G/5G',
    };

    $scenario = $m[2] === 'online' ? 'Online' : 'Offline rồi kết nối lại';
    $chars = number_format((int) $m[3], 0, ',', '.');
    $files["$network · $scenario · $chars ký tự · 100 thao tác · trễ giả lập {$m[4]} ms"] = $file;
}
        foreach ([2, 5, 10, 20, 50] as $clients) {
        $file = "many-local-$clients.json";
        if (is_readable(STORAGE_PATH . '/benchmarks/' . $file)) {
            $files["Cùng máy · $clients client · 10.000 ký tự · 100 thao tác"] = $file;
        }
    }
    $reports = [];
    foreach ($files as $title => $file) {
        $path = STORAGE_PATH . '/benchmarks/' . $file;
        $raw = is_readable($path) ? file_get_contents($path) : false;
        $data = $raw === false ? null : json_decode($raw, true);
        $reports[$title] = is_array($data) ? $data : null;
    }

    $this->view('admin/benchmarks', [
        'pageTitle' => 'Kiểm thử hiệu năng',
        'reports' => $reports,
    ], 'admin');
}

    public function printReport(): void
    {
        Auth::requireAdmin();
        $roomModel = new Room();
        $stats = $roomModel->getStatsForAdmin();

        $this->view('admin/print_report', [
            'pageTitle' => 'Báo cáo Thống kê Hệ thống CodeSync',
            'stats' => $stats,
        ], null);
    }

    public function users(): void
    {
        Auth::requireAdmin();
        $userModel = new User();
        $keyword = trim($_GET['q'] ?? '');
        $roleId = isset($_GET['role_id']) ? (int)$_GET['role_id'] : null;
        $status = trim($_GET['status'] ?? '');
        $page = max(1, (int)($_GET['page'] ?? 1));

        $total = $userModel->countSearch($keyword, $roleId ?: null, $status);
        $pagination = paginate($total, $page, 15);
        $users = $userModel->search($keyword, $roleId ?: null, $status, $pagination['per_page'], $pagination['offset']);

        $this->view('admin/users', [
            'pageTitle' => 'Quản lý Người dùng — Admin CodeSync',
            'users' => $users,
            'keyword' => $keyword,
            'selectedRoleId' => $roleId,
            'selectedStatus' => $status,
            'pagination' => $pagination,
        ], 'admin');
    }

    public function createUser(): void
    {
        Auth::requireAdmin();
        $this->requireValidCsrf();

        $fullName = trim($_POST['full_name'] ?? '');
        $email = trim(strtolower($_POST['email'] ?? ''));
        $password = $_POST['password'] ?? '123456';
        $roleId = (int)($_POST['role_id'] ?? 2);

        if ($fullName === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->flash('danger', 'Họ tên hoặc email không hợp lệ.');
            $this->redirect('admin/users');
        }

        $userModel = new User();
        if ($userModel->findByEmail($email)) {
            $this->flash('danger', 'Email đã tồn tại trong hệ thống.');
            $this->redirect('admin/users');
        }

        $userModel->create($fullName, $email, $password, $roleId === 1 ? 1 : 2);
        $this->flash('success', "Đã tạo tài khoản cho {$fullName}.");
        $this->redirect('admin/users');
    }

    public function toggleUserStatus(string $id): void
    {
        Auth::requireAdmin();
        $this->requireValidCsrf();

        $targetId = (int)$id;
        if ($targetId === Auth::id()) {
            $this->flash('warning', 'Không thể tự khóa tài khoản Quản trị đang đăng nhập.');
            $this->redirect('admin/users');
        }

        $userModel = new User();
        $u = $userModel->findById($targetId);
        if (!$u) {
            $this->flash('danger', 'Không tìm thấy người dùng.');
            $this->redirect('admin/users');
        }

        $newStatus = $u['status'] === 'active' ? 'locked' : 'active';
        $userModel->updateStatus($targetId, $newStatus);
        $this->flash('success', "Đã chuyển trạng thái tài khoản {$u['full_name']} sang '{$newStatus}'.");
        $this->redirect('admin/users');
    }

    public function updateUserRole(string $id): void
    {
        Auth::requireAdmin();
        $this->requireValidCsrf();

        $targetId = (int)$id;
        if ($targetId === Auth::id()) {
            $this->flash('warning', 'Không thể tự thay đổi vai trò của chính mình.');
            $this->redirect('admin/users');
        }

        $roleId = (int)($_POST['role_id'] ?? 2) === 1 ? 1 : 2;
        $userModel = new User();
        $userModel->updateRole($targetId, $roleId);
        $this->flash('success', 'Đã cập nhật vai trò người dùng.');
        $this->redirect('admin/users');
    }

    public function deleteUser(string $id): void
    {
        Auth::requireAdmin();
        $this->requireValidCsrf();

        $targetId = (int)$id;
        if ($targetId === Auth::id()) {
            $this->flash('warning', 'Không thể tự xóa tài khoản đang đăng nhập.');
            $this->redirect('admin/users');
        }

        $userModel = new User();
        $userModel->delete($targetId);
        $this->flash('success', 'Đã xóa người dùng khỏi hệ thống.');
        $this->redirect('admin/users');
    }

    public function rooms(): void
    {
        Auth::requireAdmin();
        $roomModel = new Room();
        $langModel = new Language();

        $keyword = trim($_GET['q'] ?? '');
        $langId = isset($_GET['language_id']) ? (int)$_GET['language_id'] : null;
        $status = trim($_GET['status'] ?? '');
        $page = max(1, (int)($_GET['page'] ?? 1));

        $total = $roomModel->countAllAdmin($keyword, $langId ?: null, $status);
        $pagination = paginate($total, $page, 15);
        $rooms = $roomModel->listAllAdmin($keyword, $langId ?: null, $status, $pagination['per_page'], $pagination['offset']);
        $languages = $langModel->all();

        $this->view('admin/rooms', [
            'pageTitle' => 'Quản lý Phòng code — Admin CodeSync',
            'rooms' => $rooms,
            'languages' => $languages,
            'keyword' => $keyword,
            'selectedLanguageId' => $langId,
            'selectedStatus' => $status,
            'pagination' => $pagination,
        ], 'admin');
    }

    public function toggleRoomStatus(string $id): void
    {
        Auth::requireAdmin();
        $this->requireValidCsrf();

        $roomModel = new Room();
        $room = $roomModel->findById((int)$id);
        if (!$room) {
            $this->flash('danger', 'Không tìm thấy phòng.');
            $this->redirect('admin/rooms');
        }

        $newStatus = $room['status'] === 'active' ? 'archived' : 'active';
        $roomModel->updateStatus((int)$id, $newStatus);
        $this->flash('success', "Đã chuyển phòng '{$room['title']}' sang trạng thái '{$newStatus}'.");
        $this->redirect('admin/rooms');
    }

    public function deleteRoom(string $id): void
    {
        Auth::requireAdmin();
        $this->requireValidCsrf();

        $roomModel = new Room();
        $roomModel->delete((int)$id);
        $this->flash('success', 'Đã xóa phòng khỏi CSDL.');
        $this->redirect('admin/rooms');
    }

    public function languages(): void
    {
        Auth::requireAdmin();
        $langModel = new Language();
        $languages = $langModel->allWithRoomCounts();

        $this->view('admin/languages', [
            'pageTitle' => 'Quản lý Ngôn ngữ — Admin CodeSync',
            'languages' => $languages,
        ], 'admin');
    }

    public function createLanguage(): void
    {
        Auth::requireAdmin();
        $this->requireValidCsrf();

        $name = trim($_POST['name'] ?? '');
        $slug = trim(strtolower($_POST['slug'] ?? ''));
        $mode = trim($_POST['codemirror_mode'] ?? 'clike');
        $ext = trim($_POST['file_ext'] ?? '.txt');
        $color = trim($_POST['badge_color'] ?? '#0d6efd');

        if ($name === '' || $slug === '') {
            $this->flash('danger', 'Tên ngôn ngữ và slug không được để trống.');
            $this->redirect('admin/languages');
        }

        $langModel = new Language();
        try {
            $langModel->create($name, $slug, $mode, $ext, $color);
            $this->flash('success', "Đã thêm ngôn ngữ '{$name}'.");
        } catch (PDOException $e) {
            $this->flash('danger', 'Ngôn ngữ hoặc slug đã tồn tại.');
        }
        $this->redirect('admin/languages');
    }

    public function updateLanguage(string $id): void
    {
        Auth::requireAdmin();
        $this->requireValidCsrf();

        $name = trim($_POST['name'] ?? '');
        $slug = trim(strtolower($_POST['slug'] ?? ''));
        $mode = trim($_POST['codemirror_mode'] ?? 'clike');
        $ext = trim($_POST['file_ext'] ?? '.txt');
        $color = trim($_POST['badge_color'] ?? '#0d6efd');

        if ($name === '' || $slug === '') {
            $this->flash('danger', 'Tên ngôn ngữ và slug không được để trống.');
            $this->redirect('admin/languages');
        }

        $langModel = new Language();
        try {
            $langModel->update((int)$id, $name, $slug, $mode, $ext, $color);
            $this->flash('success', "Đã cập nhật cấu hình ngôn ngữ '{$name}'.");
        } catch (PDOException $e) {
            $this->flash('danger', 'Tên ngôn ngữ hoặc slug đã tồn tại.');
        }
        $this->redirect('admin/languages');
    }

    public function deleteLanguage(string $id): void
    {
        Auth::requireAdmin();
        $this->requireValidCsrf();

        $langModel = new Language();
        try {
            $langModel->delete((int)$id);
            $this->flash('success', 'Đã xóa ngôn ngữ.');
        } catch (PDOException $e) {
            $this->flash('danger', 'Không thể xóa ngôn ngữ đang có phòng sử dụng.');
        }
        $this->redirect('admin/languages');
    }

    public function mailLogs(): void
    {
        Auth::requireAdmin();
        $logDir = STORAGE_PATH . DIRECTORY_SEPARATOR . 'mail_logs';
        $allLogs = [];

        if (is_dir($logDir)) {
            $files = glob($logDir . DIRECTORY_SEPARATOR . '*.json') ?: [];
            rsort($files);
            foreach ($files as $file) {
                $decoded = json_decode((string)file_get_contents($file), true);
                if (is_array($decoded)) {
                    $allLogs[] = $decoded;
                }
            }
        }

        $page = max(1, (int)($_GET['page'] ?? 1));
        $pagination = paginate(count($allLogs), $page, 15);
        $logs = array_slice($allLogs, $pagination['offset'], $pagination['per_page']);

        $this->view('admin/mail_logs', [
            'pageTitle' => 'Nhật ký Email (Mail Outbox) — Admin CodeSync',
            'logs' => $logs,
            'pagination' => $pagination,
        ], 'admin');
    }

    public function viewMailLog(string $id): void
    {
        Auth::requireAdmin();
        $safeId = preg_replace('/[^a-zA-Z0-9_]/', '', $id);
        $htmlFile = STORAGE_PATH . DIRECTORY_SEPARATOR . 'mail_logs' . DIRECTORY_SEPARATOR . $safeId . '.html';
        if (!file_exists($htmlFile)) {
            http_response_code(404);
            echo 'Không tìm thấy nội dung email.';
            return;
        }
        header('Content-Type: text/html; charset=utf-8');
        readfile($htmlFile);
    }
}