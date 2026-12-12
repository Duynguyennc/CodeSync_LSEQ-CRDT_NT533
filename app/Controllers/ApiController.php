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

        if ($label === '') {
            $label = 'Lưu lúc ' . date('H:i d/m/Y');
        }

        $snapModel = new Snapshot();
        $snapId = $snapModel->create((int)$room['id'], Auth::id(), $label, $content);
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
}
