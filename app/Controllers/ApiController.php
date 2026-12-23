<?php
/**
 * ApiController: Xu ly cac yeu cau AJAX (jQuery / fetch) cho Tim kiem, Snapshot, Thanh vien, Admin
 */
class ApiController extends Controller
{
    private function checkJsonCsrf(): void
    {
        $token = $_POST['_csrf'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null);
        if (!Auth::verifyCsrf($token)) {
            $this->json(['ok' => false, 'message' => 'CSRF token không hợp lệ.'], 403);
            exit;
        }
    }

    private function resolveRoomAccess(array $room): ?string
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

    public function searchRooms(): void
    {
        $scope = $_GET['scope'] ?? 'public';
        $keyword = trim($_GET['q'] ?? '');
        $languageId = isset($_GET['language_id']) ? (int)$_GET['language_id'] : null;

        $roomModel = new Room();
        if ($scope === 'public') {
            $page = max(1, (int)($_GET['page'] ?? 1));
            $perPage = min(50, max(1, (int)($_GET['per_page'] ?? 12)));
            $total = $roomModel->countPublic($keyword, $languageId ?: null);
            $meta = paginate($total, $page, $perPage);
            $rooms = $roomModel->listPublic($keyword, $languageId ?: null, $meta['per_page'], $meta['offset']);
            $this->json([
                'ok' => true,
                'count' => count($rooms),
                'rooms' => $rooms,
                'pagination' => $meta,
            ]);
            return;
        }

        if (!Auth::check()) {
            $this->json(['ok' => false, 'message' => 'Chưa đăng nhập.'], 401);
            return;
        }
        $rooms = $roomModel->listByUser(Auth::id(), $keyword, $languageId ?: null, $scope);

        $this->json([
            'ok' => true,
            'count' => count($rooms),
            'rooms' => $rooms,
        ]);
    }

    public function searchUsers(): void
    {
        if (!Auth::check()) {
            $this->json(['ok' => false, 'message' => 'Chưa đăng nhập.'], 401);
            return;
        }

        $q = trim($_GET['q'] ?? '');
        $roomId = isset($_GET['room_id']) ? (int)$_GET['room_id'] : null;
        if (mb_strlen($q) < 1) {
            $this->json(['ok' => true, 'users' => []]);
            return;
        }

        $userModel = new User();
        $users = $userModel->searchEmailAutocomplete($q, $roomId);
        $this->json(['ok' => true, 'users' => $users]);
    }

    public function listSnapshots(string $code): void
    {
        $roomModel = new Room();
        $room = $roomModel->findByCode($code);
        if (!$room) {
            $this->json(['ok' => false, 'message' => 'Không tìm thấy phòng.'], 404);
            return;
        }

        if ($this->resolveRoomAccess($room) === null) {
            $status = Auth::check() ? 403 : 401;
            $this->json(['ok' => false, 'message' => 'Bạn không có quyền truy cập phòng này.'], $status);
            return;
        }

        $snapModel = new Snapshot();
        $snapshots = $snapModel->listByRoom((int)$room['id']);
        $this->json(['ok' => true, 'snapshots' => $snapshots]);
    }

    public function saveSnapshot(string $code): void
    {
        if (!Auth::check()) {
            $this->json(['ok' => false, 'message' => 'Vui lòng đăng nhập để lưu Snapshot.'], 401);
            return;
        }
        $this->checkJsonCsrf();

        $roomModel = new Room();
        $room = $roomModel->findByCode($code);
        if (!$room) {
            $this->json(['ok' => false, 'message' => 'Không tìm thấy phòng.'], 404);
            return;
        }

        if ($room['status'] === 'archived') {
            $this->json(['ok' => false, 'message' => 'Phòng đang ở trạng thái Lưu trữ (chỉ đọc), không thể lưu Snapshot mới.'], 403);
            return;
        }

        $rmModel = new RoomMember();
        $perm = Auth::isAdmin() ? 'owner' : $rmModel->getPermission((int)$room['id'], Auth::id());
        if (!in_array($perm, ['owner', 'editor'], true)) {
            $this->json(['ok' => false, 'message' => 'Bạn chỉ có quyền Xem, không thể lưu Snapshot.'], 403);
            return;
        }

        $raw = file_get_contents('php://input');
        $jsonBody = json_decode($raw ?: '', true);
        $label = trim($jsonBody['version_label'] ?? ($_POST['version_label'] ?? ''));
        $content = (string)($jsonBody['content'] ?? ($_POST['content'] ?? ''));
        $fileId = isset($jsonBody['file_id']) ? (int)$jsonBody['file_id'] : (isset($_POST['file_id']) ? (int)$_POST['file_id'] : 0);

        $validFileId = null;
        if ($fileId > 0) {
            $fileModel = new RoomFile();
            $targetFile = $fileModel->findById($fileId);
            if ($targetFile && (int)$targetFile['room_id'] === (int)$room['id'] && $targetFile['node_type'] === 'file') {
                $validFileId = $fileId;
                $fileModel->updateContent($fileId, $content);
            }
        }

        if ($label === '') {
            $label = 'Lưu lúc ' . date('H:i d/m/Y');
        }

        $snapModel = new Snapshot();
        $snapId = $snapModel->create((int)$room['id'], Auth::id(), $label, $content, $validFileId);
        $created = $snapModel->findById($snapId);

        $this->json([
            'ok' => true,
            'message' => 'Đã lưu Snapshot xuống MySQL thành công!',
            'snapshot' => $created,
        ]);
    }

    public function getSnapshot(string $id): void
    {
        $snapModel = new Snapshot();
        $snap = $snapModel->findById((int)$id);
        if (!$snap) {
            $this->json(['ok' => false, 'message' => 'Không tìm thấy Snapshot.'], 404);
            return;
        }

        $roomModel = new Room();
        $room = $roomModel->findById((int)$snap['room_id']);
        if (!$room) {
            $this->json(['ok' => false, 'message' => 'Phòng không tồn tại.'], 404);
            return;
        }

        if ($this->resolveRoomAccess($room) === null) {
            $status = Auth::check() ? 403 : 401;
            $this->json(['ok' => false, 'message' => 'Không có quyền truy cập.'], $status);
            return;
        }

        $this->json(['ok' => true, 'snapshot' => $snap]);
    }

    public function deleteSnapshot(string $id): void
    {
        if (!Auth::check()) {
            $this->json(['ok' => false, 'message' => 'Chưa đăng nhập.'], 401);
            return;
        }
        $this->checkJsonCsrf();

        $snapModel = new Snapshot();
        $snap = $snapModel->findById((int)$id);
        if (!$snap) {
            $this->json(['ok' => false, 'message' => 'Không tìm thấy Snapshot.'], 404);
            return;
        }

        $roomModel = new Room();
        $room = $roomModel->findById((int)$snap['room_id']);
        if (!$room) {
            $this->json(['ok' => false, 'message' => 'Phòng không tồn tại.'], 404);
            return;
        }

        if ($room['status'] === 'archived' && !Auth::isAdmin()) {
            $this->json(['ok' => false, 'message' => 'Phòng đã lưu trữ (chỉ đọc), không thể xóa Snapshot.'], 403);
            return;
        }

        $rmModel = new RoomMember();
        $perm = Auth::isAdmin() ? 'owner' : $rmModel->getPermission((int)$snap['room_id'], Auth::id());
        if ($perm !== 'owner' && (int)$snap['created_by'] !== Auth::id()) {
            $this->json(['ok' => false, 'message' => 'Bạn không có quyền xóa Snapshot này.'], 403);
            return;
        }

        $snapModel->delete((int)$id);
        $this->json(['ok' => true, 'message' => 'Đã xóa Snapshot.']);
    }

    public function issueWsToken(string $code): void
    {
        $roomModel = new Room();
        $room = $roomModel->findByCode($code);
        if (!$room) {
            $this->json(['ok' => false, 'message' => 'Không tìm thấy phòng.'], 404);
            return;
        }

        $perm = $this->resolveRoomAccess($room);
        if ($perm === null) {
            $status = Auth::check() ? 403 : 401;
            $this->json(['ok' => false, 'message' => 'Không có quyền truy cập phòng này.'], $status);
            return;
        }

        $effectivePermission = ($room['status'] === 'archived') ? 'viewer' : $perm;
        $user = Auth::user();
        $displayName = $user ? $user['full_name'] : ('Khách-' . substr(session_id() ?: bin2hex(random_bytes(3)), 0, 4));
        $subId = $user ? ('user_' . $user['id']) : ('guest_' . substr(md5(session_id() ?: uniqid('', true)), 0, 6));

        $wsToken = Jwt::encode([
            'sub' => $subId,
            'user_id' => $user ? (int)$user['id'] : 0,
            'name' => $displayName,
            'room_code' => $room['room_code'],
            'permission' => $effectivePermission,
        ], JWT_SECRET, JWT_TTL);

        $this->json([
            'ok' => true,
            'wsToken' => $wsToken,
            'permission' => $effectivePermission,
        ]);
    }

    public function updateMember(string $code): void
    {
        if (!Auth::check()) {
            $this->json(['ok' => false, 'message' => 'Chưa đăng nhập.'], 401);
            return;
        }
        $this->checkJsonCsrf();

        $roomModel = new Room();
        $room = $roomModel->findByCode($code);
        if (!$room) {
            $this->json(['ok' => false, 'message' => 'Không tìm thấy phòng.'], 404);
            return;
        }

        $rmModel = new RoomMember();
        $myPerm = Auth::isAdmin() ? 'owner' : $rmModel->getPermission((int)$room['id'], Auth::id());
        if ($myPerm !== 'owner') {
            $this->json(['ok' => false, 'message' => 'Chỉ chủ phòng mới được thay đổi quyền thành viên.'], 403);
            return;
        }

        $targetUserId = (int)($_POST['user_id'] ?? 0);
        $action = $_POST['action'] ?? 'update';
        $permission = ($_POST['permission'] ?? 'editor') === 'viewer' ? 'viewer' : 'editor';

        if ($targetUserId === (int)$room['owner_id']) {
            $this->json(['ok' => false, 'message' => 'Không thể thay đổi quyền của Chủ phòng gốc.'], 400);
            return;
        }

        if ($action === 'remove') {
            $rmModel->remove((int)$room['id'], $targetUserId);
            $this->json(['ok' => true, 'message' => 'Đã xóa thành viên khỏi phòng.']);
            return;
        }

        $rmModel->upsert((int)$room['id'], $targetUserId, $permission);
        $this->json(['ok' => true, 'message' => 'Đã cập nhật quyền thành viên.']);
    }

    public function adminSearchUsers(): void
    {
        if (!Auth::isAdmin()) {
            $this->json(['ok' => false, 'message' => 'Forbidden'], 403);
            return;
        }
        $keyword = trim($_GET['q'] ?? '');
        $roleId = isset($_GET['role_id']) ? (int)$_GET['role_id'] : null;
        $status = trim($_GET['status'] ?? '');
        $page = max(1, (int)($_GET['page'] ?? 1));
        $perPage = min(50, max(1, (int)($_GET['per_page'] ?? 15)));

        $userModel = new User();
        $total = $userModel->countSearch($keyword, $roleId ?: null, $status);
        $meta = paginate($total, $page, $perPage);
        $users = $userModel->search($keyword, $roleId ?: null, $status, $meta['per_page'], $meta['offset']);
        $this->json([
            'ok' => true,
            'users' => $users,
            'pagination' => $meta,
            'current_user_id' => Auth::id(),
        ]);
    }

    public function adminSearchRooms(): void
    {
        if (!Auth::isAdmin()) {
            $this->json(['ok' => false, 'message' => 'Forbidden'], 403);
            return;
        }
        $keyword = trim($_GET['q'] ?? '');
        $langId = isset($_GET['language_id']) ? (int)$_GET['language_id'] : null;
        $status = trim($_GET['status'] ?? '');
        $page = max(1, (int)($_GET['page'] ?? 1));
        $perPage = min(50, max(1, (int)($_GET['per_page'] ?? 15)));

        $roomModel = new Room();
        $total = $roomModel->countAllAdmin($keyword, $langId ?: null, $status);
        $meta = paginate($total, $page, $perPage);
        $rooms = $roomModel->listAllAdmin($keyword, $langId ?: null, $status, $meta['per_page'], $meta['offset']);
        $this->json([
            'ok' => true,
            'rooms' => $rooms,
            'pagination' => $meta,
        ]);
    }

    // =========================================================================
    // ROOM FILE TREE (VS Code Explorer) & MULTI-FILE IMPORT
    // =========================================================================

    private function readJsonBody(): array
    {
        $raw = file_get_contents('php://input');
        $decoded = json_decode($raw ?: '', true);
        return is_array($decoded) ? $decoded : [];
    }

    private function isValidNodeName(string $name): bool
    {
        $trimmed = trim($name);
        if ($trimmed === '' || mb_strlen($trimmed, 'UTF-8') > 120) {
            return false;
        }
        if ($trimmed === '.' || $trimmed === '..') {
            return false;
        }
        return !preg_match('/[\/\\\\\x00-\x1F\x7F]/', $trimmed);
    }

    private function requireEditableRoom(string $code): ?array
    {
        if (!Auth::check()) {
            $this->json(['ok' => false, 'message' => 'Vui lòng đăng nhập để thao tác file.'], 401);
            return null;
        }
        $this->checkJsonCsrf();

        $roomModel = new Room();
        $room = $roomModel->findByCode($code);
        if (!$room) {
            $this->json(['ok' => false, 'message' => 'Không tìm thấy phòng.'], 404);
            return null;
        }
        if ($room['status'] === 'archived') {
            $this->json(['ok' => false, 'message' => 'Phòng đang ở trạng thái Lưu trữ (chỉ đọc).'], 403);
            return null;
        }
        $rmModel = new RoomMember();
        $perm = Auth::isAdmin() ? 'owner' : $rmModel->getPermission((int)$room['id'], Auth::id());
        if (!in_array($perm, ['owner', 'editor'], true)) {
            $this->json(['ok' => false, 'message' => 'Bạn chỉ có quyền Xem, không thể chỉnh sửa cây thư mục.'], 403);
            return null;
        }
        return $room;
    }

    public function listFiles(string $code): void
    {
        $roomModel = new Room();
        $room = $roomModel->findByCode($code);
        if (!$room) {
            $this->json(['ok' => false, 'message' => 'Không tìm thấy phòng.'], 404);
            return;
        }
        if ($this->resolveRoomAccess($room) === null) {
            $this->json(['ok' => false, 'message' => 'Bạn không có quyền truy cập phòng này.'], Auth::check() ? 403 : 401);
            return;
        }

        $fileModel = new RoomFile();
        $withContent = isset($_GET['with_content']) && $_GET['with_content'] === '1';
        if ($withContent) {
            $files = $fileModel->listFilesWithContent((int)$room['id']);
            $this->json(['ok' => true, 'files' => $files]);
            return;
        }

        $nodes = $fileModel->listByRoom((int)$room['id']);
        $this->json(['ok' => true, 'nodes' => $nodes]);
    }

    public function getFile(string $code, string $id): void
    {
        $roomModel = new Room();
        $room = $roomModel->findByCode($code);
        if (!$room) {
            $this->json(['ok' => false, 'message' => 'Không tìm thấy phòng.'], 404);
            return;
        }
        if ($this->resolveRoomAccess($room) === null) {
            $this->json(['ok' => false, 'message' => 'Bạn không có quyền truy cập phòng này.'], Auth::check() ? 403 : 401);
            return;
        }

        $fileModel = new RoomFile();
        $file = $fileModel->findById((int)$id);
        if (!$file || (int)$file['room_id'] !== (int)$room['id'] || $file['node_type'] !== 'file') {
            $this->json(['ok' => false, 'message' => 'Không tìm thấy file trong phòng.'], 404);
            return;
        }
        $file['path'] = $fileModel->buildPath((int)$file['id']);

        $this->json(['ok' => true, 'file' => $file]);
    }

    public function createFileNode(string $code): void
    {
        $room = $this->requireEditableRoom($code);
        if (!$room) {
            return;
        }

        $body = $this->readJsonBody();
        $name = trim((string)($body['name'] ?? ($_POST['name'] ?? '')));
        $nodeType = ($body['node_type'] ?? ($_POST['node_type'] ?? 'file')) === 'folder' ? 'folder' : 'file';
        $rawParentId = $body['parent_id'] ?? ($_POST['parent_id'] ?? null);
        $parentId = ($rawParentId !== null && $rawParentId !== '' && (int)$rawParentId > 0) ? (int)$rawParentId : null;
        $content = (string)($body['content'] ?? ($_POST['content'] ?? ''));

        if (!$this->isValidNodeName($name)) {
            $this->json(['ok' => false, 'message' => 'Tên file/thư mục không hợp lệ.'], 400);
            return;
        }

        $fileModel = new RoomFile();
        if ($parentId !== null) {
            $parent = $fileModel->findById($parentId);
            if (!$parent || (int)$parent['room_id'] !== (int)$room['id'] || $parent['node_type'] !== 'folder') {
                $this->json(['ok' => false, 'message' => 'Thư mục cha không hợp lệ.'], 400);
                return;
            }
        }

        if ($fileModel->existsSibling((int)$room['id'], $parentId, $name)) {
            $this->json(['ok' => false, 'message' => "Đã tồn tại mục tên '{$name}' trong cùng thư mục."], 409);
            return;
        }

        $languageId = null;
        if ($nodeType === 'file') {
            $langModel = new Language();
            $languages = $langModel->all();
            $detected = RoomFile::detectLanguageByFilename($name, $languages);
            $languageId = $detected ? (int)$detected['id'] : (int)$room['language_id'];
        }

        $nodeId = $fileModel->createNode((int)$room['id'], $parentId, $name, $nodeType, $languageId, $content, Auth::id());
        $node = $fileModel->findById($nodeId);
        if ($node) {
            $node['path'] = $fileModel->buildPath($nodeId);
        }

        $this->json([
            'ok' => true,
            'message' => $nodeType === 'folder' ? "Đã tạo thư mục '{$name}'." : "Đã tạo file '{$name}'.",
            'node' => $node,
            'nodes' => $fileModel->listByRoom((int)$room['id']),
        ]);
    }

    public function saveFileContent(string $code, string $id): void
    {
        $room = $this->requireEditableRoom($code);
        if (!$room) {
            return;
        }

        $fileModel = new RoomFile();
        $file = $fileModel->findById((int)$id);
        if (!$file || (int)$file['room_id'] !== (int)$room['id'] || $file['node_type'] !== 'file') {
            $this->json(['ok' => false, 'message' => 'Không tìm thấy file trong phòng.'], 404);
            return;
        }

        $body = $this->readJsonBody();
        $content = (string)($body['content'] ?? ($_POST['content'] ?? ''));
        if (strlen($content) > 512 * 1024) {
            $this->json(['ok' => false, 'message' => 'Nội dung file vượt quá giới hạn 512 KB.'], 413);
            return;
        }

        $fileModel->updateContent((int)$file['id'], $content);
        $this->json(['ok' => true, 'file_id' => (int)$file['id'], 'saved_at' => date('Y-m-d H:i:s')]);
    }

    public function renameFileNode(string $code, string $id): void
    {
        $room = $this->requireEditableRoom($code);
        if (!$room) {
            return;
        }

        $fileModel = new RoomFile();
        $node = $fileModel->findById((int)$id);
        if (!$node || (int)$node['room_id'] !== (int)$room['id']) {
            $this->json(['ok' => false, 'message' => 'Không tìm thấy file/thư mục.'], 404);
            return;
        }

        $body = $this->readJsonBody();
        $newName = trim((string)($body['name'] ?? ($_POST['name'] ?? '')));
        if (!$this->isValidNodeName($newName)) {
            $this->json(['ok' => false, 'message' => 'Tên mới không hợp lệ.'], 400);
            return;
        }

        $parentId = $node['parent_id'] !== null ? (int)$node['parent_id'] : null;
        if ($fileModel->existsSibling((int)$room['id'], $parentId, $newName, (int)$node['id'])) {
            $this->json(['ok' => false, 'message' => "Đã tồn tại mục tên '{$newName}' trong cùng thư mục."], 409);
            return;
        }

        if ($node['node_type'] === 'file') {
            $langModel = new Language();
            $detected = RoomFile::detectLanguageByFilename($newName, $langModel->all());
            $langId = $detected ? (int)$detected['id'] : (int)($node['language_id'] ?: $room['language_id']);
            $fileModel->rename((int)$node['id'], $newName, $langId, true);
        } else {
            $fileModel->rename((int)$node['id'], $newName);
        }

        $updated = $fileModel->findById((int)$node['id']);
        if ($updated) {
            $updated['path'] = $fileModel->buildPath((int)$node['id']);
        }

        $this->json([
            'ok' => true,
            'message' => "Đã đổi tên thành '{$newName}'.",
            'node' => $updated,
            'nodes' => $fileModel->listByRoom((int)$room['id']),
        ]);
    }

    public function deleteFileNode(string $code, string $id): void
    {
        $room = $this->requireEditableRoom($code);
        if (!$room) {
            return;
        }

        $fileModel = new RoomFile();
        $node = $fileModel->findById((int)$id);
        if (!$node || (int)$node['room_id'] !== (int)$room['id']) {
            $this->json(['ok' => false, 'message' => 'Không tìm thấy file/thư mục.'], 404);
            return;
        }

        if ($node['node_type'] === 'file' && $fileModel->countFilesInRoom((int)$room['id']) <= 1) {
            $this->json(['ok' => false, 'message' => 'Không thể xóa file cuối cùng trong phòng.'], 400);
            return;
        }

        $fileModel->delete((int)$node['id']);

        // Bao dam phong luon co it nhat 1 file
        $remaining = $fileModel->countFilesInRoom((int)$room['id']);
        if ($remaining === 0) {
            $fileModel->ensureDefaultFile($room, '');
        }

        $this->json([
            'ok' => true,
            'message' => "Đã xóa '{$node['name']}'.",
            'nodes' => $fileModel->listByRoom((int)$room['id']),
        ]);
    }

    public function importFolder(string $code): void
    {
        $room = $this->requireEditableRoom($code);
        if (!$room) {
            return;
        }

        $body = $this->readJsonBody();
        $rawFiles = $body['files'] ?? [];
        $rawBaseParent = $body['base_parent_id'] ?? null;
        $baseParentId = ($rawBaseParent !== null && $rawBaseParent !== '' && (int)$rawBaseParent > 0) ? (int)$rawBaseParent : null;

        if (!is_array($rawFiles) || empty($rawFiles)) {
            $this->json(['ok' => false, 'message' => 'Không có file mã nguồn hợp lệ nào để import.'], 400);
            return;
        }
        if (count($rawFiles) > 60) {
            $this->json(['ok' => false, 'message' => 'Tối đa 60 file mỗi lần import thư mục.'], 400);
            return;
        }

        $fileModel = new RoomFile();
        if ($baseParentId !== null) {
            $parent = $fileModel->findById($baseParentId);
            if (!$parent || (int)$parent['room_id'] !== (int)$room['id'] || $parent['node_type'] !== 'folder') {
                $baseParentId = null;
            }
        }

        $skipDirs = ['node_modules', '.git', '__pycache__', 'vendor', 'dist', 'build', '.vscode', '.idea', '.next'];
        $langModel = new Language();
        $languages = $langModel->all();

        $createdCount = 0;
        $updatedCount = 0;
        $skippedCount = 0;
        $firstFileId = null;

        foreach ($rawFiles as $item) {
            if (!is_array($item)) {
                $skippedCount++;
                continue;
            }
            $relPath = str_replace('\\', '/', trim((string)($item['path'] ?? '')));
            $relPath = ltrim($relPath, '/');
            $content = (string)($item['content'] ?? '');

            if ($relPath === '' || str_contains($relPath, '..') || str_contains($content, "\0") || strlen($content) > 512 * 1024) {
                $skippedCount++;
                continue;
            }
            if (!mb_check_encoding($content, 'UTF-8')) {
                $skippedCount++;
                continue;
            }
            if (str_starts_with($content, "\xEF\xBB\xBF")) {
                $content = substr($content, 3);
            }
            $content = str_replace(["\r\n", "\r"], "\n", $content);

            $segments = array_values(array_filter(explode('/', $relPath), fn($s) => $s !== ''));
            if (empty($segments)) {
                $skippedCount++;
                continue;
            }

            $bad = false;
            foreach ($segments as $idx => $seg) {
                if (!$this->isValidNodeName($seg)) {
                    $bad = true;
                    break;
                }
                if ($idx < count($segments) - 1 && in_array(strtolower($seg), $skipDirs, true)) {
                    $bad = true;
                    break;
                }
            }
            if ($bad) {
                $skippedCount++;
                continue;
            }

            $fileName = array_pop($segments);
            $currentParentId = $baseParentId;
            foreach ($segments as $folderName) {
                $existingFolder = $fileModel->findSibling((int)$room['id'], $currentParentId, $folderName, 'folder');
                if ($existingFolder) {
                    $currentParentId = (int)$existingFolder['id'];
                } else {
                    $currentParentId = $fileModel->createNode((int)$room['id'], $currentParentId, $folderName, 'folder', null, null, Auth::id());
                }
            }

            $existingFile = $fileModel->findSibling((int)$room['id'], $currentParentId, $fileName, 'file');
            if ($existingFile) {
                $fileModel->updateContent((int)$existingFile['id'], $content);
                $updatedCount++;
                if ($firstFileId === null) {
                    $firstFileId = (int)$existingFile['id'];
                }
            } else {
                $detected = RoomFile::detectLanguageByFilename($fileName, $languages);
                $langId = $detected ? (int)$detected['id'] : (int)$room['language_id'];
                $newId = $fileModel->createNode((int)$room['id'], $currentParentId, $fileName, 'file', $langId, $content, Auth::id());
                $createdCount++;
                if ($firstFileId === null) {
                    $firstFileId = $newId;
                }
            }
        }

        $this->json([
            'ok' => true,
            'message' => "Đã import xong: thêm {$createdCount} file, cập nhật {$updatedCount} file" . ($skippedCount > 0 ? ", bỏ qua {$skippedCount} mục." : '.'),
            'created' => $createdCount,
            'updated' => $updatedCount,
            'skipped' => $skippedCount,
            'first_file_id' => $firstFileId,
            'nodes' => $fileModel->listByRoom((int)$room['id']),
        ]);
    }

    // =========================================================================
    // SERVER-SIDE COMPILER / RUNNER (PHP XAMPP Sandbox & C++ Local/Wandbox)
    // =========================================================================

    private function removeDirRecursive(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = @scandir($dir) ?: [];
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $item;
            if (is_dir($path)) {
                $this->removeDirRecursive($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }

    private function buildSafeRunnerEnv(?string $extraBinDir = null, array $extraEnv = []): array
    {
        $allowKeys = ['PATH', 'Path', 'SYSTEMROOT', 'SystemRoot', 'COMSPEC', 'ComSpec', 'WINDIR', 'windir', 'TEMP', 'TMP', 'PATHEXT', 'HOME', 'USERPROFILE', 'LANG', 'LC_ALL'];
        $env = [];
        foreach ($allowKeys as $k) {
            $val = getenv($k);
            if ($val !== false && $val !== '') {
                $env[$k] = $val;
            }
        }
        if ($extraBinDir !== null && $extraBinDir !== '') {
            $pathKey = isset($env['PATH']) ? 'PATH' : (isset($env['Path']) ? 'Path' : 'PATH');
            $sep = DIRECTORY_SEPARATOR === '\\' ? ';' : ':';
            $env[$pathKey] = $extraBinDir . (isset($env[$pathKey]) ? $sep . $env[$pathKey] : '');
        }
        foreach ($extraEnv as $k => $v) {
            $env[$k] = $v;
        }
        return $env;
    }

    private function runProcessWithTimeout(
        array $cmd,
        string $cwd,
        string $stdin,
        int $timeoutSec = 6,
        ?array $env = null,
        int $maxOut = 262144
    ): array {
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $safeEnv = $env ?? $this->buildSafeRunnerEnv();
        $start = microtime(true);
        $proc = @proc_open($cmd, $descriptors, $pipes, $cwd, $safeEnv, ['bypass_shell' => true]);
        if (!is_resource($proc)) {
            return ['ok' => false, 'stdout' => '', 'stderr' => 'Không khởi tạo được tiến trình thực thi.', 'exit_code' => -1, 'time_ms' => 0];
        }

        if ($stdin !== '') {
            @fwrite($pipes[0], $stdin);
        }
        @fclose($pipes[0]);

        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $stdout = '';
        $stderr = '';
        $timedOut = false;
        $lastPid = 0;

        while (true) {
            $status = proc_get_status($proc);
            if (!empty($status['pid'])) {
                $lastPid = (int)$status['pid'];
            }
            $outChunk = stream_get_contents($pipes[1]);
            $errChunk = stream_get_contents($pipes[2]);
            if ($outChunk !== false && $outChunk !== '') {
                $stdout .= $outChunk;
                if (strlen($stdout) > $maxOut) {
                    $stdout = substr($stdout, 0, $maxOut) . "\n...[Output truncated at 256 KB]";
                    if (DIRECTORY_SEPARATOR === '\\' && $lastPid > 0) {
                        @exec('taskkill /F /T /PID ' . $lastPid . ' >NUL 2>&1');
                    } else {
                        proc_terminate($proc);
                    }
                    break;
                }
            }
            if ($errChunk !== false && $errChunk !== '') {
                $stderr .= $errChunk;
                if (strlen($stderr) > $maxOut) {
                    $stderr = substr($stderr, 0, $maxOut) . "\n...[Error output truncated at 256 KB]";
                    if (DIRECTORY_SEPARATOR === '\\' && $lastPid > 0) {
                        @exec('taskkill /F /T /PID ' . $lastPid . ' >NUL 2>&1');
                    } else {
                        proc_terminate($proc);
                    }
                    break;
                }
            }

            if (!$status['running']) {
                break;
            }
            if ((microtime(true) - $start) >= $timeoutSec) {
                $timedOut = true;
                if (DIRECTORY_SEPARATOR === '\\' && $lastPid > 0) {
                    @exec('taskkill /F /T /PID ' . $lastPid . ' >NUL 2>&1');
                } else {
                    proc_terminate($proc);
                }
                break;
            }
            usleep(15000);
        }

        // Drain any remaining buffered bytes after process exit
        $tailOut = @stream_get_contents($pipes[1]);
        $tailErr = @stream_get_contents($pipes[2]);
        if ($tailOut !== false && $tailOut !== '' && strlen($stdout) < $maxOut) {
            $stdout .= substr($tailOut, 0, $maxOut - strlen($stdout));
        }
        if ($tailErr !== false && $tailErr !== '' && strlen($stderr) < $maxOut) {
            $stderr .= substr($tailErr, 0, $maxOut - strlen($stderr));
        }

        @fclose($pipes[1]);
        @fclose($pipes[2]);
        $exitCode = proc_close($proc);
        $timeMs = (int)round((microtime(true) - $start) * 1000);

        if ($timedOut) {
            $stderr .= ($stderr !== '' ? "\n" : '') . "⏱ Quá thời gian thực thi (giới hạn {$timeoutSec}s).";
        }

        return [
            'ok' => true,
            'stdout' => $stdout,
            'stderr' => $stderr,
            'exit_code' => $timedOut ? 124 : $exitCode,
            'time_ms' => $timeMs,
        ];
    }

    private function findPhpCliBinary(): string
    {
        $candidates = [
            'C:\\xampp\\php\\php.exe',
            '/usr/local/bin/php',
            '/usr/bin/php',
        ];
        foreach ($candidates as $path) {
            if (is_file($path)) {
                return $path;
            }
        }
        return PHP_BINARY;
    }

    private function findGppBinary(): ?string
    {
        $candidates = [];
        $localApp = getenv('LOCALAPPDATA') ?: '';
        if ($localApp !== '') {
            $candidates[] = $localApp . '\\Microsoft\\WinGet\\Links\\g++.exe';
            $pkgMatches = @glob($localApp . '\\Microsoft\\WinGet\\Packages\\BrechtSanders.WinLibs*\\mingw64\\bin\\g++.exe') ?: [];
            foreach ($pkgMatches as $pm) {
                $candidates[] = $pm;
            }
        }
        $candidates = array_merge($candidates, [
            'C:\\msys64\\ucrt64\\bin\\g++.exe',
            'C:\\msys64\\mingw64\\bin\\g++.exe',
            'C:\\mingw64\\bin\\g++.exe',
            'C:\\MinGW\\bin\\g++.exe',
            'C:\\TDM-GCC-64\\bin\\g++.exe',
            '/usr/bin/g++',
            '/usr/local/bin/g++',
        ]);
        foreach ($candidates as $path) {
            if (is_file($path)) {
                return $path;
            }
        }
        $whereCmd = DIRECTORY_SEPARATOR === '\\' ? 'where g++ 2>NUL' : 'command -v g++ 2>/dev/null';
        $found = trim((string)@shell_exec($whereCmd));
        if ($found !== '') {
            $lines = preg_split('/\r\n|\r|\n/', $found);
            if (!empty($lines[0]) && is_file(trim($lines[0]))) {
                return trim($lines[0]);
            }
        }
        return null;
    }

    private function findPythonBinary(): ?string
    {
        $candidates = [];
        $localApp = getenv('LOCALAPPDATA') ?: '';
        if ($localApp !== '') {
            $pyDirs = @glob($localApp . '\\Programs\\Python\\Python*\\python.exe') ?: [];
            rsort($pyDirs);
            foreach ($pyDirs as $pd) {
                $candidates[] = $pd;
            }
            $storePyDirs = @glob($localApp . '\\Microsoft\\WindowsApps\\PythonSoftwareFoundation.Python.*\\python.exe') ?: [];
            rsort($storePyDirs);
            foreach ($storePyDirs as $spd) {
                $candidates[] = $spd;
            }
            $candidates[] = $localApp . '\\Microsoft\\WindowsApps\\python.exe';
        }
        $candidates = array_merge($candidates, [
            '/usr/bin/python3',
            '/usr/local/bin/python3',
        ]);
        $whereCmd = DIRECTORY_SEPARATOR === '\\' ? 'where python 2>NUL' : 'command -v python3 2>/dev/null';
        $found = trim((string)@shell_exec($whereCmd));
        if ($found !== '') {
            foreach (preg_split('/\r\n|\r|\n/', $found) as $ln) {
                $ln = trim($ln);
                if ($ln !== '') {
                    $candidates[] = $ln;
                }
            }
        }

        $checked = [];
        foreach ($candidates as $path) {
            $norm = strtolower($path);
            if (isset($checked[$norm])) {
                continue;
            }
            $checked[$norm] = true;
            $isWindowsAlias = (DIRECTORY_SEPARATOR === '\\' && stripos($path, '\\Microsoft\\WindowsApps\\python') !== false);
            if (!$isWindowsAlias && !is_file($path)) {
                continue;
            }
            $ver = $this->runProcessWithTimeout([$path, '--version'], sys_get_temp_dir(), '', 3);
            if ($ver['ok'] && $ver['exit_code'] === 0 && str_contains($ver['stdout'] . $ver['stderr'], 'Python 3.')) {
                return $path;
            }
        }
        return null;
    }

    private function findNodeBinary(): ?string
    {
        $candidates = [
            'C:\\Program Files\\nodejs\\node.exe',
            'C:\\Program Files (x86)\\nodejs\\node.exe',
            '/usr/local/bin/node',
            '/usr/bin/node',
        ];
        foreach ($candidates as $path) {
            if (is_file($path)) {
                return $path;
            }
        }
        $whereCmd = DIRECTORY_SEPARATOR === '\\' ? 'where node 2>NUL' : 'command -v node 2>/dev/null';
        $found = trim((string)@shell_exec($whereCmd));
        if ($found !== '') {
            $lines = preg_split('/\r\n|\r|\n/', $found);
            if (!empty($lines[0]) && is_file(trim($lines[0]))) {
                return trim($lines[0]);
            }
        }
        return null;
    }

    private function writeRoomWorkspaceFiles(string $tmpDir, array $roomFiles, array $allowedExts, string $entryPath, string $sourceCode): string
    {
        foreach ($roomFiles as $rf) {
            $rel = ltrim(str_replace('\\', '/', (string)$rf['path']), '/');
            if ($rel === '' || str_contains($rel, '..')) {
                continue;
            }
            $ext = strtolower(pathinfo($rel, PATHINFO_EXTENSION));
            if (!in_array($ext, $allowedExts, true)) {
                continue;
            }
            $target = $tmpDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
            $parentDir = dirname($target);
            if (!is_dir($parentDir)) {
                @mkdir($parentDir, 0700, true);
            }
            file_put_contents($target, (string)($rf['content'] ?? ''));
        }

        $entryFile = $tmpDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $entryPath);
        if (!is_dir(dirname($entryFile))) {
            @mkdir(dirname($entryFile), 0700, true);
        }
        file_put_contents($entryFile, $sourceCode);
        return $entryFile;
    }

    private function callGodboltCpp(string $sourceCode, string $stdin, array $extraFiles): array
    {
        $payload = [
            'source' => $sourceCode,
            'options' => [
                'userArguments' => '-std=c++23 -O2 -Wall',
                'executeParameters' => [
                    'args' => [],
                    'stdin' => $stdin,
                ],
                'compilerOptions' => [
                    'executorRequest' => true,
                ],
                'filters' => [
                    'execute' => true,
                ],
            ],
        ];
        if (!empty($extraFiles)) {
            $payload['files'] = array_slice($extraFiles, 0, 12);
        }

        $start = microtime(true);
        $ch = curl_init('https://godbolt.org/api/compiler/g142/compile');
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'Accept: application/json',
                'User-Agent: CodeSync-NT533/1.0',
            ],
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE),
            CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_TIMEOUT => 18,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        $raw = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        $timeMs = (int)round((microtime(true) - $start) * 1000);

        if ($raw === false || $httpCode < 200 || $httpCode >= 300) {
            return ['ok' => false, 'error' => $err !== '' ? $err : "Godbolt HTTP {$httpCode}"];
        }

        $data = json_decode($raw, true);
        if (!is_array($data)) {
            return ['ok' => false, 'error' => 'Phản hồi JSON không hợp lệ từ Godbolt.'];
        }

        $joinLines = function ($arr): string {
            if (!is_array($arr)) {
                return '';
            }
            $out = [];
            foreach ($arr as $item) {
                $out[] = is_array($item) ? (string)($item['text'] ?? '') : (string)$item;
            }
            return implode("\n", $out);
        };

        $buildCode = (int)($data['buildResult']['code'] ?? 0);
        $buildErr = trim($joinLines($data['buildResult']['stderr'] ?? []));
        $stdout = $joinLines($data['stdout'] ?? []);
        $stderr = trim($joinLines($data['stderr'] ?? []));
        $exitCode = isset($data['code']) ? (int)$data['code'] : $buildCode;

        if ($buildCode !== 0 && $stderr === '') {
            $stderr = $buildErr;
        } elseif ($buildErr !== '') {
            $stderr = $stderr !== '' ? ($buildErr . "\n" . $stderr) : $buildErr;
        }
        if (!empty($data['timedOut'])) {
            $stderr .= ($stderr !== '' ? "\n" : '') . '⏱ Quá thời gian thực thi trên Godbolt.';
            $exitCode = 124;
        }

        return [
            'ok' => true,
            'engine' => 'Godbolt GCC 14.2 (C++23)',
            'stdout' => $stdout,
            'stderr' => $stderr,
            'exit_code' => $exitCode,
            'time_ms' => $timeMs,
        ];
    }

    public function runCode(string $code): void
    {
        $this->checkJsonCsrf();

        $roomModel = new Room();
        $room = $roomModel->findByCode($code);
        if (!$room) {
            $this->json(['ok' => false, 'message' => 'Không tìm thấy phòng.'], 404);
            return;
        }
        if ($this->resolveRoomAccess($room) === null) {
            $this->json(['ok' => false, 'message' => 'Bạn không có quyền chạy mã nguồn trong phòng này.'], Auth::check() ? 403 : 401);
            return;
        }

        $body = $this->readJsonBody();
        $language = strtolower(trim((string)($body['language'] ?? '')));
        $sourceCode = (string)($body['code'] ?? '');
        $stdin = (string)($body['stdin'] ?? '');
        $defaultNames = [
            'cpp' => 'main.cpp',
            'php' => 'main.php',
            'python' => 'main.py',
            'javascript' => 'main.js',
        ];
        $entryPath = ltrim(str_replace('\\', '/', trim((string)($body['entry_path'] ?? 'main'))), '/');
        if ($entryPath === '' || str_contains($entryPath, '..')) {
            $entryPath = $defaultNames[$language] ?? 'main.txt';
        }

        if (strlen($sourceCode) > 512 * 1024) {
            $this->json(['ok' => false, 'message' => 'Mã nguồn vượt quá 512 KB.'], 413);
            return;
        }

        $fileModel = new RoomFile();
        $roomFiles = $fileModel->listFilesWithContent((int)$room['id']);

        if ($language === 'php') {
            $tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'codesync_php_' . bin2hex(random_bytes(6));
            @mkdir($tmpDir, 0700, true);
            try {
                $entryFile = $this->writeRoomWorkspaceFiles($tmpDir, $roomFiles, ['php', 'phtml', 'inc', 'txt', 'json', 'csv'], $entryPath, $sourceCode);
                $bootFile = $tmpDir . DIRECTORY_SEPARATOR . '_codesync_boot.php';
                file_put_contents($bootFile, '<?php ob_start();');

                $phpBin = $this->findPhpCliBinary();
                $disabled = 'exec,shell_exec,system,passthru,popen,proc_open,pcntl_exec,curl_exec,curl_multi_exec,chmod,chown,symlink,link,putenv,mail';
                $cmd = [
                    $phpBin,
                    '-d', 'display_errors=1',
                    '-d', 'error_reporting=E_ALL',
                    '-d', 'max_execution_time=6',
                    '-d', 'memory_limit=128M',
                    '-d', 'open_basedir=' . $tmpDir,
                    '-d', 'disable_functions=' . $disabled,
                    '-d', 'auto_prepend_file=' . $bootFile,
                    $entryFile,
                ];
                $res = $this->runProcessWithTimeout($cmd, dirname($entryFile), $stdin, 7, $this->buildSafeRunnerEnv());
                $res['engine'] = 'PHP 8.2 Local Sandbox';
                $this->json($res);
                return;
            } finally {
                $this->removeDirRecursive($tmpDir);
            }
        }

        if ($language === 'python') {
            $pyBin = $this->findPythonBinary();
            if ($pyBin === null) {
                $this->json([
                    'ok' => false,
                    'fallback_client' => true,
                    'engine' => 'Python Server',
                    'message' => 'Máy chủ chưa cài Python 3, đang chuyển sang Pyodide WASM...',
                ]);
                return;
            }
            $tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'codesync_py_' . bin2hex(random_bytes(6));
            @mkdir($tmpDir, 0700, true);
            try {
                $entryFile = $this->writeRoomWorkspaceFiles($tmpDir, $roomFiles, ['py', 'txt', 'json', 'csv', 'ini'], $entryPath, $sourceCode);
                $pyEnv = $this->buildSafeRunnerEnv(null, [
                    'PYTHONIOENCODING' => 'utf-8',
                    'PYTHONUTF8' => '1',
                    'PYTHONPATH' => $tmpDir,
                ]);
                $res = $this->runProcessWithTimeout([$pyBin, '-I', '-X', 'utf8', $entryFile], dirname($entryFile), $stdin, 6, $pyEnv);
                $res['engine'] = 'Python 3 Local Sandbox';
                $this->json($res);
                return;
            } finally {
                $this->removeDirRecursive($tmpDir);
            }
        }

        if ($language === 'javascript') {
            $nodeBin = $this->findNodeBinary();
            if ($nodeBin === null) {
                $this->json([
                    'ok' => false,
                    'fallback_client' => true,
                    'engine' => 'Node.js Server',
                    'message' => 'Máy chủ chưa cài Node.js, đang chuyển sang Web Worker...',
                ]);
                return;
            }
            $tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'codesync_js_' . bin2hex(random_bytes(6));
            @mkdir($tmpDir, 0700, true);
            try {
                $entryFile = $this->writeRoomWorkspaceFiles($tmpDir, $roomFiles, ['js', 'mjs', 'cjs', 'json', 'txt'], $entryPath, $sourceCode);
                $res = $this->runProcessWithTimeout(
                    [$nodeBin, '--max-old-space-size=128', $entryFile],
                    dirname($entryFile),
                    $stdin,
                    6,
                    $this->buildSafeRunnerEnv()
                );
                $res['engine'] = 'Node.js Local Sandbox';
                $this->json($res);
                return;
            } finally {
                $this->removeDirRecursive($tmpDir);
            }
        }

        if ($language === 'cpp') {
            // Tier 1: Local MinGW / GCC g++ (C++20, offline, multi-file linking)
            $gppBin = $this->findGppBinary();
            if ($gppBin !== null) {
                $tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'codesync_cpp_' . bin2hex(random_bytes(6));
                @mkdir($tmpDir, 0700, true);
                try {
                    $entryFile = $this->writeRoomWorkspaceFiles($tmpDir, $roomFiles, ['cpp', 'cc', 'cxx', 'c', 'h', 'hpp', 'txt'], $entryPath, $sourceCode);
                    $compileSources = [$entryFile];
                    $entryReal = strtolower(str_replace('\\', '/', $entryFile));
                    foreach ($roomFiles as $rf) {
                        $rel = ltrim(str_replace('\\', '/', (string)$rf['path']), '/');
                        if ($rel === '' || str_contains($rel, '..')) {
                            continue;
                        }
                        $ext = strtolower(pathinfo($rel, PATHINFO_EXTENSION));
                        if (!in_array($ext, ['cpp', 'cc', 'cxx', 'c'], true)) {
                            continue;
                        }
                        $full = $tmpDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
                        if (strtolower(str_replace('\\', '/', $full)) === $entryReal) {
                            continue;
                        }
                        $content = (string)($rf['content'] ?? '');
                        if (is_file($full) && !preg_match('/\bint\s+main\s*\(/', $content)) {
                            $compileSources[] = $full;
                        }
                    }

                    $gppEnv = $this->buildSafeRunnerEnv(dirname($gppBin));
                    $outBin = $tmpDir . DIRECTORY_SEPARATOR . (DIRECTORY_SEPARATOR === '\\' ? 'program.exe' : 'program');
                    $compileCmd = array_merge(
                        [$gppBin, '-std=c++20', '-O2', '-Wall', '-I' . $tmpDir, '-I' . dirname($entryFile)],
                        $compileSources,
                        ['-o', $outBin]
                    );
                    $compile = $this->runProcessWithTimeout($compileCmd, $tmpDir, '', 12, $gppEnv);
                    if (!$compile['ok'] || $compile['exit_code'] !== 0) {
                        $this->json([
                            'ok' => true,
                            'engine' => 'Local g++ (C++20)',
                            'stdout' => $compile['stdout'],
                            'stderr' => $compile['stderr'] ?: 'Biên dịch C++ thất bại.',
                            'exit_code' => $compile['exit_code'],
                            'time_ms' => $compile['time_ms'],
                        ]);
                        return;
                    }
                    $run = $this->runProcessWithTimeout([$outBin], $tmpDir, $stdin, 6, $gppEnv);
                    $run['engine'] = 'Local g++ (C++20)';
                    $this->json($run);
                    return;
                } finally {
                    $this->removeDirRecursive($tmpDir);
                }
            }

            // Tier 2: Godbolt Compiler Explorer GCC 14.2 (C++23, ~1.8s)
            $extraGodbolt = [];
            $extraWandbox = [];
            foreach ($roomFiles as $rf) {
                $rel = ltrim(str_replace('\\', '/', (string)$rf['path']), '/');
                if ($rel === '' || $rel === $entryPath || str_contains($rel, '..')) {
                    continue;
                }
                $ext = strtolower(pathinfo($rel, PATHINFO_EXTENSION));
                if (in_array($ext, ['h', 'hpp', 'cpp', 'cc', 'c'], true)) {
                    $cnt = (string)($rf['content'] ?? '');
                    $extraGodbolt[] = ['filename' => $rel, 'contents' => $cnt];
                    $extraWandbox[] = ['file' => $rel, 'code' => $cnt];
                }
            }

            $gbRes = $this->callGodboltCpp($sourceCode, $stdin, $extraGodbolt);
            if ($gbRes['ok']) {
                $this->json($gbRes);
                return;
            }

            // Tier 3: Wandbox API (IPv4, 18s timeout) final fallback
            $payload = [
                'compiler' => 'gcc-head',
                'code' => $sourceCode,
                'stdin' => $stdin,
                'options' => 'warning,gnu++2b',
                'save' => false,
            ];
            if (!empty($extraWandbox)) {
                $payload['codes'] = array_slice($extraWandbox, 0, 10);
            }

            $start = microtime(true);
            $payloadJson = json_encode($payload, JSON_UNESCAPED_UNICODE);
            $respRaw = false;
            $httpErr = '';

            if (function_exists('curl_init')) {
                $ch = curl_init('https://wandbox.org/api/compile.json');
                curl_setopt_array($ch, [
                    CURLOPT_POST => true,
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_HTTPHEADER => [
                        'Content-Type: application/json',
                        'Accept: application/json',
                        'User-Agent: CodeSync-NT533/1.0',
                    ],
                    CURLOPT_POSTFIELDS => $payloadJson,
                    CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
                    CURLOPT_CONNECTTIMEOUT => 8,
                    CURLOPT_TIMEOUT => 18,
                    CURLOPT_SSL_VERIFYPEER => true,
                    CURLOPT_SSL_VERIFYHOST => 2,
                ]);
                $execRes = curl_exec($ch);
                if ($execRes === false) {
                    $httpErr = curl_error($ch);
                } else {
                    $respRaw = $execRes;
                }
                curl_close($ch);
            }

            $timeMs = (int)round((microtime(true) - $start) * 1000);
            if ($respRaw === false) {
                $gbErr = (string)($gbRes['error'] ?? '');
                $this->json([
                    'ok' => false,
                    'engine' => 'C++ Compiler (Godbolt / Wandbox)',
                    'message' => 'Không kết nối được trình biên dịch C++ online. Godbolt: ' . $gbErr . ' | Wandbox: ' . ($httpErr !== '' ? $httpErr : 'Timeout'),
                ], 502);
                return;
            }
            $data = json_decode($respRaw, true);
            if (!is_array($data)) {
                $this->json([
                    'ok' => false,
                    'engine' => 'Wandbox C++ API',
                    'message' => 'Phản hồi không hợp lệ từ Wandbox API.',
                ], 502);
                return;
            }
            $stderr = trim(((string)($data['compiler_error'] ?? '')) . "\n" . ((string)($data['program_error'] ?? '')));
            $stdout = (string)($data['program_output'] ?? '');
            $exitCode = isset($data['status']) ? (int)$data['status'] : 0;

            $this->json([
                'ok' => true,
                'engine' => 'Wandbox GCC (C++23)',
                'stdout' => $stdout,
                'stderr' => $stderr,
                'exit_code' => $exitCode,
                'time_ms' => $timeMs,
            ]);
            return;
        }

        $this->json(['ok' => false, 'message' => "Ngôn ngữ '{$language}' chạy trực tiếp trên trình duyệt hoặc chưa được hỗ trợ ở server."], 400);
    }

    // =========================================================================
    // HYBRID AI ASSISTANT (Google Gemini API + Offline Rule-Based Fallback)
    // =========================================================================

    private function extractFirstCodeBlock(string $text): string
    {
        if (preg_match('/```(?:[a-zA-Z0-9_+#-]*)\s*\r?\n([\s\S]*?)```/', $text, $m)) {
            return rtrim($m[1], "\r\n");
        }
        return '';
    }

    private function callGeminiApi(
        string $model,
        string $systemText,
        string $userPrompt,
        array $history,
        bool $useMinimalThinking = true
    ): array {
        $contents = [];
        foreach (array_slice($history, -4) as $turn) {
            if (!is_array($turn)) {
                continue;
            }
            $role = ($turn['role'] ?? '') === 'model' ? 'model' : 'user';
            $txt = trim(mb_substr((string)($turn['text'] ?? ''), 0, 1200, 'UTF-8'));
            if ($txt === '') {
                continue;
            }
            $contents[] = [
                'role' => $role,
                'parts' => [['text' => $txt]],
            ];
        }
        $contents[] = [
            'role' => 'user',
            'parts' => [['text' => $userPrompt]],
        ];

        $genConfig = [
            'temperature' => 0.35,
            'maxOutputTokens' => 1400,
        ];
        if ($useMinimalThinking && preg_match('/^gemini-3/i', $model) && !str_contains(strtolower($model), 'lite')) {
            $genConfig['thinkingConfig'] = ['thinkingLevel' => 'minimal'];
        }

        $payload = [
            'systemInstruction' => [
                'parts' => [['text' => $systemText]],
            ],
            'contents' => $contents,
            'generationConfig' => $genConfig,
        ];

        $url = 'https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode($model) . ':generateContent';
        $payloadJson = json_encode($payload, JSON_UNESCAPED_UNICODE);

        if (!function_exists('curl_init')) {
            return ['ok' => false, 'http_code' => 0, 'error' => 'PHP cURL chưa được bật.'];
        }

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'Accept: application/json',
                'x-goog-api-key: ' . GEMINI_API_KEY,
            ],
            CURLOPT_POSTFIELDS => $payloadJson,
            CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 35,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        $respRaw = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr = curl_error($ch);
        curl_close($ch);

        if ($respRaw === false) {
            return ['ok' => false, 'http_code' => $httpCode, 'error' => $curlErr !== '' ? $curlErr : 'Không kết nối được Gemini API.'];
        }

        $data = json_decode($respRaw, true);
        if ($httpCode < 200 || $httpCode >= 300 || !is_array($data)) {
            $apiMsg = is_array($data) ? trim((string)($data['error']['message'] ?? '')) : '';
            $errText = $apiMsg !== '' ? "HTTP {$httpCode}: {$apiMsg}" : "HTTP {$httpCode} từ Gemini API";
            return ['ok' => false, 'http_code' => $httpCode, 'error' => $errText];
        }

        $parts = $data['candidates'][0]['content']['parts'] ?? [];
        $chunks = [];
        if (is_array($parts)) {
            foreach ($parts as $p) {
                if (is_array($p) && empty($p['thought']) && isset($p['text']) && is_string($p['text'])) {
                    $chunks[] = $p['text'];
                }
            }
        }
        $reply = trim(implode("\n", $chunks));
        if ($reply === '') {
            return ['ok' => false, 'http_code' => $httpCode, 'error' => 'Gemini trả về phản hồi rỗng.'];
        }

        return ['ok' => true, 'http_code' => $httpCode, 'reply' => $reply];
    }

    private function buildOfflineAiReply(
        string $action,
        string $prompt,
        string $code,
        string $selection,
        string $fileName,
        string $language,
        string $consoleOutput,
        bool $hasGeminiKey = false
    ): array {
        $target = trim($selection) !== '' ? $selection : $code;
        $lines = preg_split('/\r?\n/', $target);
        $lineCount = count($lines);
        $langLower = strtolower(trim($language));

        // 1. Static checks
        $issues = [];
        $pairs = ['(' => ')', '[' => ']', '{' => '}'];
        $counts = ['(' => 0, ')' => 0, '[' => 0, ']' => 0, '{' => 0, '}' => 0];
        foreach (str_split($target) as $ch) {
            if (isset($counts[$ch])) {
                $counts[$ch]++;
            }
        }
        foreach ($pairs as $open => $close) {
            if ($counts[$open] !== $counts[$close]) {
                $issues[] = "Cặp ngoặc `{$open}{$close}` chưa cân bằng ({$counts[$open]} mở / {$counts[$close]} đóng).";
            }
        }

        if ($langLower === 'python') {
            foreach ($lines as $idx => $ln) {
                $trimLn = trim($ln);
                if (preg_match('/^(def|class|if|elif|else|for|while|try|except|finally|with)\b/', $trimLn) && !str_ends_with(preg_replace('/#.*$/', '', $trimLn), ':')) {
                    $issues[] = 'Dòng ' . ($idx + 1) . ': Có thể thiếu dấu `:` ở cuối câu lệnh khối.';
                }
                if (str_contains($ln, "\t") && preg_match('/^ +/', $ln)) {
                    $issues[] = 'Dòng ' . ($idx + 1) . ': Trộn tab và dấu cách (dễ gây `IndentationError`).';
                }
            }
        } elseif ($langLower === 'php') {
            if (!str_contains($code, '<?php') && !str_contains($code, '<?=')) {
                $issues[] = 'Chưa thấy thẻ mở `<?php` ở đầu file.';
            }
            if (preg_match('/\b(exec|shell_exec|system|passthru|proc_open|popen)\s*\(/i', $target)) {
                $issues[] = 'Hàm thực thi lệnh hệ thống (`exec/system/...`) bị khóa trong PHP Sandbox của CodeSync.';
            }
        } elseif ($langLower === 'cpp') {
            if (!str_contains($code, '#include')) {
                $issues[] = 'Chưa thấy `#include` (ví dụ `#include <iostream>`).';
            }
            if (preg_match('/\b(cout|cin|endl|vector|string)\b/', $target) && !str_contains($code, 'std::') && !str_contains($code, 'using namespace std')) {
                $issues[] = 'Dùng `cout/cin/vector/string` nhưng chưa có `using namespace std;` hoặc tiền tố `std::`.';
            }
        } elseif ($langLower === 'javascript') {
            if (preg_match('/\bvar\s+\w+/', $target)) {
                $issues[] = 'Nên thay `var` bằng `const` hoặc `let` để tránh lỗi scope.';
            }
            if (preg_match('/[^=!<>]==[^=]/', $target)) {
                $issues[] = 'Phát hiện phép so sánh lỏng `==`, nên ưu tiên `===`.';
            }
        } elseif ($langLower === 'sql') {
            if (preg_match('/\b(DELETE|UPDATE)\b/i', $target) && !preg_match('/\bWHERE\b/i', $target)) {
                $issues[] = 'Phát hiện `UPDATE`/`DELETE` không có `WHERE` (rất dễ sửa/xóa nhầm toàn bộ bảng).';
            }
        } elseif ($langLower === 'html') {
            if (preg_match('/<div\b/i', $target) && substr_count(strtolower($target), '<div') !== substr_count(strtolower($target), '</div')) {
                $issues[] = 'Số thẻ `<div>` mở và `</div>` đóng chưa khớp.';
            }
        }

        // 2. Console error diagnosis
        $consoleHints = [];
        $errMap = [
            'SyntaxError' => 'Lỗi cú pháp: kiểm tra dấu `:`, ngoặc `() [] {}`, dấu phẩy hoặc dấu nháy.',
            'IndentationError' => 'Lỗi thụt lề Python: đảm bảo các dòng cùng khối thụt đúng 4 dấu cách.',
            'NameError' => 'Biến/hàm chưa được khai báo hoặc viết sai chính tả tên.',
            'ZeroDivisionError' => 'Lỗi chia cho `0`: thêm kiểm tra `if b != 0` trước phép chia.',
            'ReferenceError' => 'Biến/hàm JS chưa được định nghĩa trong scope hiện tại.',
            'TypeError' => 'Sai kiểu dữ liệu hoặc gọi thuộc tính trên `null` / `undefined` / `None`.',
            "expected ';'" => 'C++/PHP thiếu dấu chấm phẩy `;` ở cuối câu lệnh.',
            'no such table' => 'Bảng SQL không tồn tại trong DB mẫu (thử `languages`, `rooms`, `users`, `snapshots`).',
            'Fatal error' => 'Lỗi nghiêm trọng PHP: xem kỹ dòng báo lỗi ngay phía sau `in ... on line ...`.',
        ];
        if (trim($consoleOutput) !== '') {
            foreach ($errMap as $needle => $hint) {
                if (stripos($consoleOutput, $needle) !== false) {
                    $consoleHints[] = "**{$needle}**: {$hint}";
                }
            }
        }

        // 3. Language-specific snippet templates
        $snippets = [
            'python' => "def solve():\n    # TODO: Viết logic xử lý chính\n    data = [1, 2, 3, 4, 5]\n    print(\"Kết quả:\", sum(data))\n\nif __name__ == \"__main__\":\n    solve()",
            'javascript' => "function solve(items = [1, 2, 3, 4, 5]) {\n  const total = items.reduce((acc, x) => acc + x, 0);\n  console.log('Kết quả:', total);\n  return total;\n}\n\nsolve();",
            'php' => "<?php\nfunction solve(array \$items): int {\n    return array_sum(\$items);\n}\n\necho 'Kết quả: ' . solve([1, 2, 3, 4, 5]);",
            'cpp' => "#include <iostream>\n#include <vector>\nusing namespace std;\n\nint main() {\n    vector<int> a = {1, 2, 3, 4, 5};\n    int sum = 0;\n    for (int x : a) sum += x;\n    cout << \"Ket qua: \" << sum << endl;\n    return 0;\n}",
            'sql' => "SELECT l.name AS language_name, COUNT(r.id) AS total_rooms\nFROM languages l\nLEFT JOIN rooms r ON r.language_id = l.id\nGROUP BY l.id, l.name\nORDER BY total_rooms DESC;",
            'html' => "<div class=\"card p-3 shadow-sm\">\n  <h5 class=\"mb-2\">CodeSync Component</h5>\n  <p class=\"text-muted mb-2\">Nội dung mẫu HTML/CSS.</p>\n  <button class=\"btn btn-primary btn-sm\" onclick=\"alert('Hello CodeSync!')\">Bấm thử</button>\n</div>",
        ];
        $snippet = $snippets[$langLower] ?? $snippets['python'];
        $langTag = in_array($langLower, ['python', 'javascript', 'php', 'cpp', 'sql', 'html'], true) ? $langLower : '';

        // 4. Build response by action
        $suggestedCode = '';
        $replyParts = [];

        if ($action === 'explain') {
            $symbols = [];
            if (preg_match_all('/^\s*(?:def|class|function)\s+([a-zA-Z_][a-zA-Z0-9_]*)/m', $target, $sm)) {
                $symbols = array_slice(array_unique($sm[1]), 0, 8);
            }
            $scopeLabel = trim($selection) !== '' ? 'đoạn code đang bôi đen' : "file `{$fileName}`";
            $replyParts[] = "**Phân tích nhanh {$scopeLabel}** ({$language}, {$lineCount} dòng):";
            if (!empty($symbols)) {
                $replyParts[] = '- **Hàm / lớp chính:** ' . implode(', ', array_map(fn($s) => "`{$s}`", $symbols)) . '.';
            } else {
                $replyParts[] = '- Code dạng tuần tự/script ngắn gọn, không có nhiều hàm lồng nhau.';
            }
            if (preg_match('/\b(for|while|foreach)\b/', $target)) {
                $replyParts[] = '- Có sử dụng **vòng lặp** để duyệt dữ liệu.';
            }
            if (preg_match('/\b(if|else|elif|switch)\b/', $target)) {
                $replyParts[] = '- Có sử dụng **rẽ nhánh điều kiện** để kiểm tra logic.';
            }
            if (!empty($issues)) {
                $replyParts[] = "\n**Lưu ý nhanh:**\n- " . implode("\n- ", array_slice($issues, 0, 4));
            }
            $replyParts[] = "\n*(Chế độ Offline Helper — dán `GEMINI_API_KEY` vào `.env` để giải thích sâu từng dòng bằng Gemini.)*";
        } elseif ($action === 'debug') {
            $replyParts[] = "**Kiểm tra lỗi cho `{$fileName}` ({$language}):**";
            if (!empty($consoleHints)) {
                $replyParts[] = "\n**Từ output Console:**\n- " . implode("\n- ", $consoleHints);
            }
            if (!empty($issues)) {
                $replyParts[] = "\n**Kiểm tra tĩnh phát hiện:**\n- " . implode("\n- ", array_slice($issues, 0, 6));
            }
            if (empty($consoleHints) && empty($issues)) {
                $replyParts[] = '- Không thấy lỗi cú pháp cơ bản (ngoặc cân bằng, cấu trúc ổn).';
                $replyParts[] = '- Gợi ý: bấm **Run Code** và giữ tick **Kèm Console** rồi bấm **Sửa lỗi** lại nếu có lỗi runtime.';
            }
        } elseif ($action === 'complete') {
            $suggestedCode = $snippet;
            $replyParts[] = "Gợi ý đoạn mẫu **{$language}** để viết tiếp (bạn có thể bấm **Chèn vào Editor**):";
            $replyParts[] = "```{$langTag}\n{$snippet}\n```";
        } elseif ($action === 'optimize') {
            $replyParts[] = "**Gợi ý tối ưu & làm sạch `{$fileName}` ({$lineCount} dòng):**";
            if (!empty($issues)) {
                $replyParts[] = '- Sửa trước các cảnh báo: ' . implode(' ', array_slice($issues, 0, 3));
            }
            if ($lineCount > 40) {
                $replyParts[] = '- Nên tách các đoạn logic dài thành hàm nhỏ có tên rõ nghĩa.';
            }
            $replyParts[] = '- Thêm comment ngắn cho đầu vào/đầu ra của từng hàm chính.';
            $replyParts[] = '- Kiểm tra các trường hợp biên (mảng rỗng, giá trị `null`/`0`, input sai định dạng).';
            $suggestedCode = $snippet;
            $replyParts[] = "\nKhung hàm gọn mẫu:\n```{$langTag}\n{$snippet}\n```";
        } else {
            $pLow = mb_strtolower($prompt, 'UTF-8');
            if (str_contains($pLow, 'lỗi') || str_contains($pLow, 'bug') || str_contains($pLow, 'fix') || str_contains($pLow, 'error')) {
                return $this->buildOfflineAiReply('debug', $prompt, $code, $selection, $fileName, $language, $consoleOutput, $hasGeminiKey);
            }
            if (str_contains($pLow, 'giải thích') || str_contains($pLow, 'explain') || str_contains($pLow, 'là gì')) {
                return $this->buildOfflineAiReply('explain', $prompt, $code, $selection, $fileName, $language, $consoleOutput, $hasGeminiKey);
            }
            if (str_contains($pLow, 'tối ưu') || str_contains($pLow, 'comment') || str_contains($pLow, 'refactor')) {
                return $this->buildOfflineAiReply('optimize', $prompt, $code, $selection, $fileName, $language, $consoleOutput, $hasGeminiKey);
            }
            if (str_contains($pLow, 'viết') || str_contains($pLow, 'ví dụ') || str_contains($pLow, 'mẫu') || str_contains($pLow, 'sample')) {
                return $this->buildOfflineAiReply('complete', $prompt, $code, $selection, $fileName, $language, $consoleOutput, $hasGeminiKey);
            }
            if ($hasGeminiKey) {
                $replyParts[] = 'Đã nhận API key Gemini, nhưng kết nối tới Google AI đang tạm lỗi/quá thời gian nên chuyển sang chế độ **Offline Helper** dự phòng.';
                $replyParts[] = "Bạn có thể thử gửi lại sau vài giây, dùng 4 nút nhanh (**Giải thích**, **Sửa lỗi**, **Viết tiếp**, **Tối ưu**), hoặc bấm **`Ctrl+Space`** để gợi ý cú pháp cho **{$language}**.";
            } else {
                $replyParts[] = "Mình đang chạy ở **Offline Helper** (chưa bật Gemini API).";
                $replyParts[] = "Bạn có thể thử 4 nút nhanh (**Giải thích**, **Sửa lỗi**, **Viết tiếp**, **Tối ưu**) hoặc bấm **`Ctrl+Space`** ngay trong CodeMirror để gợi ý cú pháp cho **{$language}**.";
                $replyParts[] = "\nĐể chat hỏi tự do thông minh như Gemini, bạn chỉ cần thêm `GEMINI_API_KEY=...` (lấy miễn phí tại Google AI Studio) vào file `.env` — **không cần khởi động lại server**.";
            }
        }

        return [
            'reply' => implode("\n", $replyParts),
            'suggested_code' => $suggestedCode,
        ];
    }

    public function aiAssist(string $code): void
    {
        $roomModel = new Room();
        $room = $roomModel->findByCode($code);
        if (!$room) {
            $this->json(['ok' => false, 'message' => 'Không tìm thấy phòng.'], 404);
            return;
        }

        if ($this->resolveRoomAccess($room) === null) {
            $this->json(['ok' => false, 'message' => 'Bạn không có quyền truy cập phòng này.'], Auth::check() ? 403 : 401);
            return;
        }

        $this->checkJsonCsrf();

        // Simple per-session rate limit: max 20 requests / 60 seconds
        $now = time();
        $hits = $_SESSION['ai_assist_hits'] ?? [];
        $hits = array_values(array_filter(is_array($hits) ? $hits : [], fn($t) => is_int($t) && ($now - $t) < 60));
        if (count($hits) >= 20) {
            $this->json(['ok' => false, 'message' => 'Bạn gửi yêu cầu quá nhanh (tối đa 20 lượt/phút). Vui lòng chờ vài giây.'], 429);
            return;
        }
        $hits[] = $now;
        $_SESSION['ai_assist_hits'] = $hits;

        $body = $this->readJsonBody();
        $allowedActions = ['chat', 'explain', 'debug', 'complete', 'optimize'];
        $action = strtolower(trim((string)($body['action'] ?? 'chat')));
        if (!in_array($action, $allowedActions, true)) {
            $action = 'chat';
        }

        $prompt = trim(mb_substr((string)($body['prompt'] ?? ''), 0, 2000, 'UTF-8'));
        $sourceCode = mb_substr((string)($body['code'] ?? ''), 0, 18000, 'UTF-8');
        $selection = mb_substr((string)($body['selection'] ?? ''), 0, 6000, 'UTF-8');
        $fileName = trim(mb_substr((string)($body['file_name'] ?? 'main.txt'), 0, 120, 'UTF-8'));
        $language = trim(mb_substr((string)($body['language'] ?? ($room['language_slug'] ?? 'text')), 0, 40, 'UTF-8'));
        $consoleOutput = mb_substr((string)($body['console_output'] ?? ''), 0, 3000, 'UTF-8');
        $history = is_array($body['history'] ?? null) ? $body['history'] : [];

        $start = microtime(true);
        $fallbackReason = '';

        // 1. Try Google Gemini API if configured
        if (GEMINI_API_KEY !== '') {
            $actionHints = [
                'explain' => 'Hãy giải thích ngắn gọn, dễ hiểu đoạn code dưới đây (mục đích, luồng chính, điểm cần chú ý).',
                'debug' => 'Hãy tìm lỗi cú pháp/logic (dựa thêm vào output Console nếu có), giải thích nguyên nhân và đưa ra bản code đã sửa.',
                'complete' => 'Hãy gợi ý phần code viết tiếp phù hợp với file hiện tại. Đặt phần code có thể chèn trực tiếp trong 1 code block markdown.',
                'optimize' => 'Hãy tối ưu/làm sạch code, thêm comment tiếng Việt ngắn gọn ở chỗ cần thiết và đưa bản cải tiến trong 1 code block markdown.',
                'chat' => $prompt !== '' ? $prompt : 'Hãy xem xét đoạn code dưới đây và đưa ra góp ý hữu ích.',
            ];
            $taskLine = $actionHints[$action];
            if ($action !== 'chat' && $prompt !== '') {
                $taskLine .= "\nYêu cầu thêm: {$prompt}";
            }

            $contextParts = [
                "Yêu cầu: {$taskLine}",
                "File: {$fileName} | Ngôn ngữ: {$language}",
            ];
            if (trim($selection) !== '') {
                $contextParts[] = "Đoạn code đang bôi đen:\n```{$language}\n{$selection}\n```";
            }
            if (trim($sourceCode) !== '') {
                $contextParts[] = "Nội dung file hiện tại:\n```{$language}\n{$sourceCode}\n```";
            }
            if (trim($consoleOutput) !== '') {
                $contextParts[] = "Output / Lỗi Console gần nhất:\n```\n{$consoleOutput}\n```";
            }

            $systemText = 'Bạn là trợ lý lập trình ngắn gọn bên trong IDE cộng tác CodeSync (hỗ trợ Python, JavaScript, PHP, C++, SQL, HTML/CSS). '
                . 'Luôn trả lời bằng tiếng Việt rõ ràng, súc tích, thực tế (ưu tiên gạch đầu dòng). '
                . 'Khi sửa lỗi hoặc tối ưu toàn file, hãy trả về đầy đủ mã nguồn hoàn chỉnh trong MỘT code block markdown có tên ngôn ngữ để nút Áp dụng thay thế gọn gàng; nếu chỉ sửa 1 hàm thì đưa đúng hàm đó.';

            $userMessage = implode("\n\n", $contextParts);
            $primaryModel = GEMINI_MODEL !== '' ? GEMINI_MODEL : 'gemini-3.5-flash';
            $candidateModels = array_values(array_unique([$primaryModel, 'gemini-3.5-flash-lite', 'gemini-3.6-flash']));
            $usedModel = $primaryModel;
            $gemRes = ['ok' => false, 'http_code' => 0, 'error' => 'Không gọi được Gemini API'];

            foreach ($candidateModels as $modelName) {
                $usedModel = $modelName;
                $modelSystemText = $systemText
                    . " Bạn đang chạy trên model {$modelName} của Google Gemini API; nếu được hỏi tên model hãy trả lời chính xác là {$modelName}, không tự nhận phiên bản khác.";
                $gemRes = $this->callGeminiApi($modelName, $modelSystemText, $userMessage, $history, true);
                if (!$gemRes['ok'] && (int)$gemRes['http_code'] === 400 && stripos((string)($gemRes['error'] ?? ''), 'thinking') !== false) {
                    $gemRes = $this->callGeminiApi($modelName, $modelSystemText, $userMessage, $history, false);
                }
                if ($gemRes['ok']) {
                    break;
                }
                $hc = (int)$gemRes['http_code'];
                if ($hc === 401 || $hc === 403) {
                    break;
                }
                if (!in_array($hc, [0, 404, 429, 503, 504], true)) {
                    break;
                }
            }

            if ($gemRes['ok']) {
                $timeMs = (int)round((microtime(true) - $start) * 1000);
                $reply = $gemRes['reply'];
                $this->json([
                    'ok' => true,
                    'mode' => 'gemini',
                    'engine' => "Google Gemini ({$usedModel})",
                    'reply' => $reply,
                    'suggested_code' => $this->extractFirstCodeBlock($reply),
                    'time_ms' => $timeMs,
                ]);
                return;
            }
            $fallbackReason = (string)($gemRes['error'] ?? 'Không gọi được Gemini API');
        }

        // 2. Offline Rule-Based Helper fallback
        $offline = $this->buildOfflineAiReply($action, $prompt, $sourceCode, $selection, $fileName, $language, $consoleOutput, GEMINI_API_KEY !== '');
        $timeMs = (int)round((microtime(true) - $start) * 1000);
        $this->json([
            'ok' => true,
            'mode' => $fallbackReason !== '' ? 'offline_fallback' : 'offline',
            'engine' => 'CodeSync Offline Helper',
            'reply' => $offline['reply'],
            'suggested_code' => $offline['suggested_code'],
            'fallback_reason' => $fallbackReason,
            'time_ms' => $timeMs,
        ]);
    }
}
