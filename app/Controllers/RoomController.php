<?php
/**
 * RoomController: Tao phong, Editor CRDT (cap JWT), In an code, Cai dat & Moi qua Email
 */
class RoomController extends Controller
{
    private function resolveAccess(array $room): ?string
    {
        $user = Auth::user();
        if ($user) {
            if (($user['role_name'] ?? '') === 'admin') {
                return 'owner';
            }
            $rmModel = new RoomMember();
            $perm = $rmModel->getPermission((int)$room['id'], (int)$user['id']);
            if ($perm !== null) {
                return $perm;
            }
        }
        if ($room['visibility'] === 'public' && $room['status'] === 'active') {
            return 'viewer';
        }
        return null;
    }

    public function create(): void
    {
        Auth::requireLogin();
        $this->requireValidCsrf();

        $title = trim($_POST['title'] ?? '');
        $description = trim($_POST['description'] ?? '');
        $languageId = (int)($_POST['language_id'] ?? 1);
        $visibility = ($_POST['visibility'] ?? 'private') === 'public' ? 'public' : 'private';

        $importedContent = null;
        $importedFileName = null;
        $folderFiles = null;
        if (isset($_FILES['source_file']) && is_array($_FILES['source_file']) && ($_FILES['source_file']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            $upload = $_FILES['source_file'];
            if (($upload['error'] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK) {
                $this->flash('danger', 'Không thể tải file lên. Vui lòng thử lại.');
                $this->redirect('dashboard');
            }
            $maxBytes = 512 * 1024;
            if ((int)($upload['size'] ?? 0) > $maxBytes) {
                $this->flash('danger', 'File quá lớn (tối đa 512 KB).');
                $this->redirect('dashboard');
            }
            $rawContent = @file_get_contents((string)($upload['tmp_name'] ?? ''));
            if ($rawContent === false) {
                $this->flash('danger', 'Không đọc được nội dung file đã tải lên.');
                $this->redirect('dashboard');
            }
            if (str_contains($rawContent, "\0")) {
                $this->flash('danger', 'Không hỗ trợ file nhị phân. Vui lòng chọn file mã nguồn văn bản (UTF-8).');
                $this->redirect('dashboard');
            }
            if (!mb_check_encoding($rawContent, 'UTF-8')) {
                $this->flash('danger', 'File phải sử dụng bảng mã UTF-8 hợp lệ.');
                $this->redirect('dashboard');
            }
            if (str_starts_with($rawContent, "\xEF\xBB\xBF")) {
                $rawContent = substr($rawContent, 3);
            }
            $importedContent = str_replace(["\r\n", "\r"], "\n", $rawContent);
            $importedFileName = basename((string)($upload['name'] ?? 'imported_file'));
            if ($title === '') {
                $title = $importedFileName;
            }
        } else {
            $rawFolderJson = trim((string)($_POST['folder_files_json'] ?? ''));
            if ($rawFolderJson !== '') {
                if (strlen($rawFolderJson) > 6 * 1024 * 1024) {
                    $this->flash('danger', 'Dữ liệu thư mục quá lớn (tối đa 6 MB sau khi lọc).');
                    $this->redirect('dashboard');
                }
                $decoded = json_decode($rawFolderJson, true);
                if (!is_array($decoded) || empty($decoded)) {
                    $this->flash('danger', 'Dữ liệu thư mục không hợp lệ hoặc không có file mã nguồn nào.');
                    $this->redirect('dashboard');
                }
                if (count($decoded) > 60) {
                    $this->flash('danger', 'Tối đa 60 file mỗi lần import thư mục khi tạo phòng.');
                    $this->redirect('dashboard');
                }
                $folderFiles = $decoded;
                if ($title === '') {
                    $firstPath = str_replace('\\', '/', ltrim((string)($folderFiles[0]['path'] ?? ''), '/'));
                    $firstParts = array_values(array_filter(explode('/', $firstPath), fn($s) => $s !== ''));
                    $title = !empty($firstParts) ? $firstParts[0] : 'Imported Folder';
                }
            }
        }

        if ($title === '') {
            $this->flash('danger', 'Tên phòng không được để trống.');
            $this->redirect('dashboard');
        }

        $roomModel = new Room();
        $rmModel = new RoomMember();
        $snapModel = new Snapshot();
        $langModel = new Language();

        $lang = $langModel->findById($languageId);
        if (!$lang) {
            $languageId = 1;
            $lang = $langModel->findById(1);
        }

        $userId = Auth::id();
        $roomCode = $roomModel->generateUniqueCode();
        $roomId = $roomModel->create($roomCode, $title, $description, $languageId, $userId, $visibility);
        $rmModel->upsert($roomId, $userId, 'owner');
        $fileModel = new RoomFile();

        if ($folderFiles !== null) {
            $res = $fileModel->importBatch($roomId, null, $folderFiles, $languageId, $langModel->all(), $userId);
            if ($res['first_file_id'] !== null) {
                $snapshotLabel = "v1.0 - Import thư mục ({$res['created']} file)";
                $snapModel->create($roomId, $userId, $snapshotLabel, (string)$res['first_file_content'], (int)$res['first_file_id']);
                $this->flash('success', "Đã tạo phòng '{$title}' (Mã: {$roomCode}) — đã import {$res['created']} file từ thư mục.");
            } else {
                $starterCode = $this->defaultStarterCode($lang['slug'] ?? 'python', $title);
                $fileName = 'main' . ($lang['file_ext'] ?? '.txt');
                $fileId = $fileModel->createNode($roomId, null, $fileName, 'file', $languageId, $starterCode, $userId);
                $snapModel->create($roomId, $userId, 'v1.0 - Khởi tạo phòng', $starterCode, $fileId);
                $this->flash('success', "Đã tạo phòng '{$title}' (Mã: {$roomCode}).");
            }
        } elseif ($importedContent !== null) {
            $fileName = $importedFileName ?: ('main' . ($lang['file_ext'] ?? '.txt'));
            $fileId = $fileModel->createNode($roomId, null, $fileName, 'file', $languageId, $importedContent, $userId);
            $snapshotLabel = 'v1.0 - Import: ' . mb_substr($importedFileName, 0, 80, 'UTF-8');
            $snapModel->create($roomId, $userId, $snapshotLabel, $importedContent, $fileId);
            $this->flash('success', "Đã tạo phòng '{$title}' (Mã: {$roomCode}).");
        } else {
            $starterCode = $this->defaultStarterCode($lang['slug'] ?? 'python', $title);
            $fileName = 'main' . ($lang['file_ext'] ?? '.txt');
            $fileId = $fileModel->createNode($roomId, null, $fileName, 'file', $languageId, $starterCode, $userId);
            $snapModel->create($roomId, $userId, 'v1.0 - Khởi tạo phòng', $starterCode, $fileId);
            $this->flash('success', "Đã tạo phòng '{$title}' (Mã: {$roomCode}).");
        }

        $this->redirect('rooms/' . $roomCode);
    }

    private function defaultStarterCode(string $slug, string $title): string
    {
        switch ($slug) {
            case 'python':
                return "# {$title}\n# Soạn thảo cộng tác thời gian thực với LSEQ CRDT\n\ndef main():\n    print(\"Hello from CodeSync!\")\n\nif __name__ == \"__main__\":\n    main()\n";
            case 'javascript':
                return "// {$title}\n// Soạn thảo cộng tác thời gian thực với LSEQ CRDT\n\nfunction main() {\n  console.log('Hello from CodeSync!');\n}\n\nmain();\n";
            case 'php':
                return "<?php\n// {$title}\n\nfunction greet(string \$name): string {\n    return \"Xin chào, \" . \$name;\n}\n\necho greet('CodeSync');\n";
            case 'cpp':
                return "// {$title}\n#include <iostream>\nusing namespace std;\n\nint main() {\n    cout << \"Hello from CodeSync!\" << endl;\n    return 0;\n}\n";
            case 'sql':
                return "-- {$title}\nSELECT id, title, room_code, created_at\nFROM rooms\nORDER BY created_at DESC;\n";
            default:
                return "<!-- {$title} -->\n<div class=\"container py-4\">\n  <h1>Hello CodeSync!</h1>\n</div>\n";
        }
    }

    public function editor(string $code): void
    {
        $roomModel = new Room();
        $room = $roomModel->findByCode($code);

        if (!$room) {
            $this->flash('danger', 'Không tìm thấy phòng mã: ' . $code);
            $this->redirect(Auth::check() ? 'dashboard' : 'explore');
        }

        $permission = $this->resolveAccess($room);
        if ($permission === null) {
            if (!Auth::check()) {
                Auth::requireLogin();
            }
            $this->flash('danger', 'Phòng này ở chế độ Riêng tư. Bạn cần được chủ phòng mời để truy cập.');
            $this->redirect('dashboard');
        }

        $isOwner = ($permission === 'owner');
        $isArchived = ($room['status'] === 'archived');
        $effectivePermission = $isArchived ? 'viewer' : $permission;

        $rmModel = new RoomMember();
        $snapModel = new Snapshot();
        $fileModel = new RoomFile();
        $langModel = new Language();
        $members = $rmModel->listMembers((int)$room['id']);
        $snapshots = $snapModel->listByRoom((int)$room['id']);
        $latestSnapshot = $snapModel->getLatestByRoom((int)$room['id']);
        $defaultCode = $latestSnapshot ? $latestSnapshot['content'] : '';

        $activeFile = $fileModel->ensureDefaultFile($room, $defaultCode);
        $requestedFileId = isset($_GET['file']) ? (int)$_GET['file'] : 0;
        if ($requestedFileId > 0) {
            $cand = $fileModel->findById($requestedFileId);
            if ($cand && (int)$cand['room_id'] === (int)$room['id'] && $cand['node_type'] === 'file') {
                $activeFile = $cand;
            }
        }
        $roomFiles = $fileModel->listByRoom((int)$room['id']);
        $activeFilePath = $fileModel->buildPath((int)$activeFile['id']);
        $languages = $langModel->all();

        $user = Auth::user();
        $displayName = $user ? $user['full_name'] : ('Khách-' . substr(session_id() ?: bin2hex(random_bytes(3)), 0, 4));
        $subId = $user ? ('user_' . $user['id']) : ('guest_' . substr(md5(session_id() ?: uniqid('', true)), 0, 6));

        // Cap ve JWT ngan han tu PHP MVC sang WebSocket Relay Server
        $wsToken = Jwt::encode([
            'sub' => $subId,
            'user_id' => $user ? (int)$user['id'] : 0,
            'name' => $displayName,
            'room_code' => $room['room_code'],
            'permission' => $effectivePermission,
        ], JWT_SECRET, JWT_TTL);

        $this->view('rooms/editor', [
            'pageTitle' => $room['title'] . ' [' . $room['room_code'] . '] — CodeSync',
            'room' => $room,
            'permission' => $effectivePermission,
            'isOwner' => $isOwner,
            'isArchived' => $isArchived,
            'members' => $members,
            'snapshots' => $snapshots,
            'roomFiles' => $roomFiles,
            'activeFile' => $activeFile,
            'activeFilePath' => $activeFilePath,
            'languages' => $languages,
            'initialCode' => (string)($activeFile['content'] ?? ''),
            'wsToken' => $wsToken,
            'displayName' => $displayName,
        ]);
    }

    public function printView(string $code): void
    {
        $roomModel = new Room();
        $room = $roomModel->findByCode($code);

        if (!$room) {
            $this->flash('danger', 'Không tìm thấy phòng để in.');
            $this->redirect('');
        }

        $permission = $this->resolveAccess($room);
        if ($permission === null) {
            Auth::requireLogin();
            $this->flash('danger', 'Bạn không có quyền xem bản in của phòng này.');
            $this->redirect('dashboard');
        }

        $rmModel = new RoomMember();
        $snapModel = new Snapshot();
        $snapshotId = isset($_GET['snapshot_id']) ? (int)$_GET['snapshot_id'] : 0;
        $snapshot = $snapshotId > 0 ? $snapModel->findById($snapshotId) : $snapModel->getLatestByRoom((int)$room['id']);
        if ($snapshot && (int)$snapshot['room_id'] !== (int)$room['id']) {
            $snapshot = $snapModel->getLatestByRoom((int)$room['id']);
        }

        $members = $rmModel->listMembers((int)$room['id']);

        $this->view('rooms/print', [
            'pageTitle' => 'Bản in mã nguồn: ' . $room['title'],
            'room' => $room,
            'snapshot' => $snapshot,
            'members' => $members,
        ], null);
    }

    public function settings(string $code): void
    {
        Auth::requireLogin();
        $roomModel = new Room();
        $room = $roomModel->findByCode($code);

        if (!$room) {
            $this->flash('danger', 'Không tìm thấy phòng.');
            $this->redirect('dashboard');
        }

        $permission = $this->resolveAccess($room);
        if ($permission !== 'owner') {
            $this->flash('danger', 'Chỉ Chủ phòng hoặc Quản trị viên mới được phép chỉnh sửa cài đặt phòng.');
            $this->redirect('rooms/' . $room['room_code']);
        }

        $rmModel = new RoomMember();
        $invModel = new Invitation();
        $langModel = new Language();

        $this->view('rooms/settings', [
            'pageTitle' => 'Cài đặt phòng: ' . $room['title'],
            'room' => $room,
            'members' => $rmModel->listMembers((int)$room['id']),
            'invitations' => $invModel->listByRoom((int)$room['id']),
            'languages' => $langModel->all(),
        ]);
    }

    public function update(string $code): void
    {
        Auth::requireLogin();
        $this->requireValidCsrf();

        $roomModel = new Room();
        $room = $roomModel->findByCode($code);
        if (!$room || $this->resolveAccess($room) !== 'owner') {
            $this->flash('danger', 'Bạn không có quyền cập nhật phòng này.');
            $this->redirect('dashboard');
        }

        $title = trim($_POST['title'] ?? $room['title']);
        $description = trim($_POST['description'] ?? '');
        $languageId = (int)($_POST['language_id'] ?? $room['language_id']);
        $visibility = ($_POST['visibility'] ?? 'private') === 'public' ? 'public' : 'private';
        $status = ($_POST['status'] ?? 'active') === 'archived' ? 'archived' : 'active';

        if ($title === '') {
            $this->flash('danger', 'Tên phòng không được để trống.');
            $this->redirect('rooms/' . $room['room_code'] . '/settings');
        }

        $roomModel->update((int)$room['id'], $title, $description, $languageId, $visibility, $status);
        $this->flash('success', 'Đã cập nhật thông tin phòng thành công.');
        $this->redirect('rooms/' . $room['room_code'] . '/settings');
    }

    public function delete(string $code): void
    {
        Auth::requireLogin();
        $this->requireValidCsrf();

        $roomModel = new Room();
        $room = $roomModel->findByCode($code);
        if (!$room || $this->resolveAccess($room) !== 'owner') {
            $this->flash('danger', 'Bạn không có quyền xóa phòng này.');
            $this->redirect('dashboard');
        }

        $roomModel->delete((int)$room['id']);
        $this->flash('success', "Đã xóa phòng '{$room['title']}' ({$room['room_code']}).");
        $this->redirect('dashboard');
    }

    public function invite(string $code): void
    {
        Auth::requireLogin();
        $this->requireValidCsrf();

        $roomModel = new Room();
        $room = $roomModel->findByCode($code);
        if (!$room || $this->resolveAccess($room) !== 'owner') {
            $this->flash('danger', 'Chỉ chủ phòng mới có quyền gửi lời mời cộng tác.');
            $this->redirect('dashboard');
        }

        $email = trim(strtolower($_POST['invitee_email'] ?? ''));
        $permission = ($_POST['permission'] ?? 'editor') === 'viewer' ? 'viewer' : 'editor';

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->flash('danger', 'Địa chỉ email người nhận không hợp lệ.');
            $this->redirect('rooms/' . $room['room_code'] . '/settings');
        }

        $invModel = new Invitation();
        $inv = $invModel->create((int)$room['id'], Auth::id(), $email, $permission);

        $acceptLink = fullUrl('invitations/accept?token=' . urlencode($inv['token']));
        $inviter = Auth::user()['full_name'] ?? 'Thành viên CodeSync';
        $roleLabel = $permission === 'editor' ? 'Chỉnh sửa (Editor)' : 'Chỉ xem (Viewer)';

        $html = '
            <div style="font-family:Arial,sans-serif;max-width:600px;margin:auto;padding:24px;border:1px solid #cbd5e1;border-radius:12px;">
                <h2 style="color:#0f172a;margin-top:0;">Lời mời cộng tác mã nguồn — CodeSync</h2>
                <p><strong>' . e($inviter) . '</strong> đã mời bạn tham gia phòng lập trình cộng tác:</p>
                <div style="background:#f8fafc;padding:14px 18px;border-radius:8px;margin:16px 0;border-left:4px solid #2563eb;">
                    <p style="margin:4px 0;"><strong>Tên phòng:</strong> ' . e($room['title']) . '</p>
                    <p style="margin:4px 0;"><strong>Mã phòng:</strong> <code>' . e($room['room_code']) . '</code></p>
                    <p style="margin:4px 0;"><strong>Quyền được cấp:</strong> ' . e($roleLabel) . '</p>
                </div>
                <p><a href="' . e($acceptLink) . '" style="display:inline-block;padding:12px 22px;background:#2563eb;color:#fff;text-decoration:none;border-radius:8px;font-weight:bold;">Chấp nhận lời mời &amp; Vào phòng</a></p>
                <p style="font-size:12px;color:#64748b;">Nếu nút không hoạt động, mở liên kết: ' . e($acceptLink) . '</p>
            </div>';

        $mailRes = Mailer::send($email, "[CodeSync] Lời mời tham gia phòng: {$room['title']}", $html);
        $this->flash('success', "Đã tạo lời mời gửi tới {$email}. {$mailRes['message']}");
        $this->redirect('rooms/' . $room['room_code'] . '/settings');
    }

    public function acceptInvitation(): void
    {
        $token = trim($_GET['token'] ?? '');
        if ($token === '') {
            $this->flash('danger', 'Thiếu mã xác nhận lời mời.');
            $this->redirect('');
        }

        if (!Auth::check()) {
            Auth::requireLogin();
        }

        $invModel = new Invitation();
        $inv = $invModel->findByToken($token);
        if (!$inv) {
            $this->flash('danger', 'Lời mời không tồn tại.');
            $this->redirect('dashboard');
        }
        if ($inv['status'] === 'accepted') {
            $this->flash('warning', 'Lời mời này đã được sử dụng trước đó.');
            $this->redirect('dashboard');
        }
        if ($inv['status'] === 'expired' || strtotime($inv['expires_at']) < time()) {
            $invModel->markExpired((int)$inv['id']);
            $this->flash('danger', 'Lời mời đã hết hạn.');
            $this->redirect('dashboard');
        }

        $currentEmail = strtolower(trim(Auth::user()['email'] ?? ''));
        $inviteeEmail = strtolower(trim($inv['invitee_email'] ?? ''));
        if (!Auth::isAdmin() && $currentEmail !== $inviteeEmail) {
            $this->flash('danger', "Lời mời này được gửi cho địa chỉ {$inv['invitee_email']}. Vui lòng đăng nhập đúng tài khoản để xác nhận.");
            $this->redirect('dashboard');
        }

        $rmModel = new RoomMember();
        $existingPerm = $rmModel->getPermission((int)$inv['room_id'], Auth::id());
        if ($existingPerm !== 'owner') {
            $rmModel->upsert((int)$inv['room_id'], Auth::id(), $inv['permission']);
        }
        $invModel->markAccepted((int)$inv['id']);

        $this->flash('success', "Bạn đã tham gia phòng '{$inv['room_title']}' với quyền {$inv['permission']}.");
        $this->redirect('rooms/' . $inv['room_code']);
    }

    public function deleteInvitation(string $code, string $id): void
    {
        Auth::requireLogin();
        $this->requireValidCsrf();

        $roomModel = new Room();
        $room = $roomModel->findByCode($code);
        if (!$room || $this->resolveAccess($room) !== 'owner') {
            $this->flash('danger', 'Chỉ chủ phòng mới có quyền thu hồi lời mời.');
            $this->redirect('dashboard');
        }

        $invModel = new Invitation();
        $inv = $invModel->findById((int)$id);
        if (!$inv || (int)$inv['room_id'] !== (int)$room['id']) {
            $this->flash('danger', 'Không tìm thấy lời mời trong phòng này.');
            $this->redirect('rooms/' . $room['room_code'] . '/settings');
        }

        $invModel->delete((int)$inv['id']);
        $this->flash('success', "Đã thu hồi lời mời gửi tới {$inv['invitee_email']}.");
        $this->redirect('rooms/' . $room['room_code'] . '/settings');
    }

    public function declineInvitation(string $id): void
    {
        Auth::requireLogin();
        $this->requireValidCsrf();

        $invModel = new Invitation();
        $inv = $invModel->findById((int)$id);
        if (!$inv || $inv['status'] !== 'pending') {
            $this->flash('warning', 'Lời mời không tồn tại hoặc đã được xử lý.');
            $this->redirect('dashboard');
        }

        $currentEmail = strtolower(trim(Auth::user()['email'] ?? ''));
        $inviteeEmail = strtolower(trim($inv['invitee_email'] ?? ''));
        if (!Auth::isAdmin() && $currentEmail !== $inviteeEmail) {
            $this->flash('danger', 'Bạn không có quyền từ chối lời mời này.');
            $this->redirect('dashboard');
        }

        $invModel->delete((int)$inv['id']);
        $this->flash('info', "Đã từ chối lời mời tham gia phòng '{$inv['room_title']}'.");
        $this->redirect('dashboard');
    }

    public function joinByCode(): void
    {
        $code = strtolower(trim($_POST['room_code'] ?? ''));
        if ($code === '') {
            $this->flash('warning', 'Vui lòng nhập mã phòng cần tham gia.');
            $this->redirect(Auth::check() ? 'dashboard' : 'explore');
        }

        $roomModel = new Room();
        $room = $roomModel->findByCode($code);
        if (!$room) {
            $this->flash('danger', "Không tìm thấy phòng có mã '{$code}'.");
            $this->redirect(Auth::check() ? 'dashboard' : 'explore');
        }

        $this->redirect('rooms/' . $room['room_code']);
    }
}
