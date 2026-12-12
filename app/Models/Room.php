<?php
/**
 * Model Room: Quan ly phong soan thao cong tac, tim kiem AJAX va thong ke Admin
 */
class Room
{
    private PDO $db;

    public function __construct()
    {
        $this->db = Database::getConnection();
    }

    public function generateUniqueCode(): string
    {
        $chars = 'abcdefghjkmnpqrstuvwxyz23456789';
        do {
            $p1 = '';
            $p2 = '';
            $p3 = '';
            for ($i = 0; $i < 3; $i++) {
                $p1 .= $chars[random_int(0, strlen($chars) - 1)];
                $p3 .= $chars[random_int(0, strlen($chars) - 1)];
            }
            for ($i = 0; $i < 4; $i++) {
                $p2 .= $chars[random_int(0, strlen($chars) - 1)];
            }
            $code = "{$p1}-{$p2}-{$p3}";
        } while ($this->findByCode($code) !== null);

        return $code;
    }

    public function create(
        string $roomCode,
        string $title,
        string $description,
        int $languageId,
        int $ownerId,
        string $visibility = 'private'
    ): int {
        $stmt = $this->db->prepare(
            'INSERT INTO rooms (room_code, title, description, language_id, owner_id, visibility, status)
             VALUES (?, ?, ?, ?, ?, ?, "active")'
        );
        $stmt->execute([$roomCode, trim($title), trim($description), $languageId, $ownerId, $visibility]);
        return (int)$this->db->lastInsertId();
    }

    public function update(int $id, string $title, string $description, int $languageId, string $visibility, string $status): bool
    {
        $stmt = $this->db->prepare(
            'UPDATE rooms
             SET title = ?, description = ?, language_id = ?, visibility = ?, status = ?
             WHERE id = ?'
        );
        return $stmt->execute([trim($title), trim($description), $languageId, $visibility, $status, $id]);
    }

    public function updateStatus(int $id, string $status): bool
    {
        $stmt = $this->db->prepare('UPDATE rooms SET status = ? WHERE id = ?');
        return $stmt->execute([$status, $id]);
    }

    public function delete(int $id): bool
    {
        $stmt = $this->db->prepare('DELETE FROM rooms WHERE id = ?');
        return $stmt->execute([$id]);
    }

    public function findByCode(string $code): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT r.*,
                    l.name AS language_name, l.slug AS language_slug, l.codemirror_mode, l.file_ext, l.badge_color,
                    u.full_name AS owner_name, u.email AS owner_email,
                    (SELECT COUNT(*) FROM room_members rm WHERE rm.room_id = r.id) AS member_count,
                    (SELECT COUNT(*) FROM snapshots s WHERE s.room_id = r.id) AS snapshot_count
             FROM rooms r
             INNER JOIN languages l ON l.id = r.language_id
             INNER JOIN users u ON u.id = r.owner_id
             WHERE r.room_code = ?
             LIMIT 1'
        );
        $stmt->execute([strtolower(trim($code))]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    public function findById(int $id): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT r.*,
                    l.name AS language_name, l.codemirror_mode, l.file_ext, l.badge_color,
                    u.full_name AS owner_name, u.email AS owner_email
             FROM rooms r
             INNER JOIN languages l ON l.id = r.language_id
             INNER JOIN users u ON u.id = r.owner_id
             WHERE r.id = ?
             LIMIT 1'
        );
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    public function countPublic(string $keyword = '', ?int $languageId = null): int
    {
        $sql = 'SELECT COUNT(*) FROM rooms r WHERE r.visibility = "public" AND r.status = "active"';
        $params = [];

        if ($keyword !== '') {
            $sql .= ' AND (r.title LIKE ? OR r.room_code LIKE ? OR r.description LIKE ?)';
            $like = '%' . $keyword . '%';
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
        }
        if ($languageId !== null && $languageId > 0) {
            $sql .= ' AND r.language_id = ?';
            $params[] = $languageId;
        }

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        return (int)$stmt->fetchColumn();
    }

    public function listPublic(string $keyword = '', ?int $languageId = null, int $limit = 30, int $offset = 0): array
    {
        $sql = 'SELECT r.*,
                       l.name AS language_name, l.file_ext, l.badge_color,
                       u.full_name AS owner_name,
                       (SELECT COUNT(*) FROM room_members rm WHERE rm.room_id = r.id) AS member_count,
                       (SELECT COUNT(*) FROM snapshots s WHERE s.room_id = r.id) AS snapshot_count
                FROM rooms r
                INNER JOIN languages l ON l.id = r.language_id
                INNER JOIN users u ON u.id = r.owner_id
                WHERE r.visibility = "public" AND r.status = "active"';
        $params = [];

        if ($keyword !== '') {
            $sql .= ' AND (r.title LIKE ? OR r.room_code LIKE ? OR r.description LIKE ?)';
            $like = '%' . $keyword . '%';
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
        }
        if ($languageId !== null && $languageId > 0) {
            $sql .= ' AND r.language_id = ?';
            $params[] = $languageId;
        }

        $sql .= ' ORDER BY r.updated_at DESC LIMIT ' . max(1, (int)$limit) . ' OFFSET ' . max(0, (int)$offset);
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    public function listByUser(int $userId, string $keyword = '', ?int $languageId = null, string $scope = 'all'): array
    {
        $sql = 'SELECT r.*, rm.permission AS my_permission,
                       l.name AS language_name, l.file_ext, l.badge_color,
                       u.full_name AS owner_name,
                       (SELECT COUNT(*) FROM room_members rm2 WHERE rm2.room_id = r.id) AS member_count,
                       (SELECT COUNT(*) FROM snapshots s WHERE s.room_id = r.id) AS snapshot_count
                FROM room_members rm
                INNER JOIN rooms r ON r.id = rm.room_id
                INNER JOIN languages l ON l.id = r.language_id
                INNER JOIN users u ON u.id = r.owner_id
                WHERE rm.user_id = ?';
        $params = [$userId];

        if ($scope === 'owned') {
            $sql .= ' AND rm.permission = "owner"';
        } elseif ($scope === 'shared') {
            $sql .= ' AND rm.permission <> "owner"';
        }

        if ($keyword !== '') {
            $sql .= ' AND (r.title LIKE ? OR r.room_code LIKE ? OR r.description LIKE ?)';
            $like = '%' . $keyword . '%';
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
        }
        if ($languageId !== null && $languageId > 0) {
            $sql .= ' AND r.language_id = ?';
            $params[] = $languageId;
        }

        $sql .= ' ORDER BY r.updated_at DESC';
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    public function countAllAdmin(string $keyword = '', ?int $languageId = null, string $status = ''): int
    {
        $sql = 'SELECT COUNT(*)
                FROM rooms r
                INNER JOIN users u ON u.id = r.owner_id
                WHERE 1=1';
        $params = [];

        if ($keyword !== '') {
            $sql .= ' AND (r.title LIKE ? OR r.room_code LIKE ? OR u.full_name LIKE ?)';
            $like = '%' . $keyword . '%';
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
        }
        if ($languageId !== null && $languageId > 0) {
            $sql .= ' AND r.language_id = ?';
            $params[] = $languageId;
        }
        if ($status !== '' && in_array($status, ['active', 'archived'], true)) {
            $sql .= ' AND r.status = ?';
            $params[] = $status;
        }

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        return (int)$stmt->fetchColumn();
    }

    public function listAllAdmin(
        string $keyword = '',
        ?int $languageId = null,
        string $status = '',
        ?int $limit = null,
        int $offset = 0
    ): array {
        $sql = 'SELECT r.*,
                       l.name AS language_name, l.file_ext, l.badge_color,
                       u.full_name AS owner_name, u.email AS owner_email,
                       (SELECT COUNT(*) FROM room_members rm WHERE rm.room_id = r.id) AS member_count,
                       (SELECT COUNT(*) FROM snapshots s WHERE s.room_id = r.id) AS snapshot_count
                FROM rooms r
                INNER JOIN languages l ON l.id = r.language_id
                INNER JOIN users u ON u.id = r.owner_id
                WHERE 1=1';
        $params = [];

        if ($keyword !== '') {
            $sql .= ' AND (r.title LIKE ? OR r.room_code LIKE ? OR u.full_name LIKE ?)';
            $like = '%' . $keyword . '%';
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
        }
        if ($languageId !== null && $languageId > 0) {
            $sql .= ' AND r.language_id = ?';
            $params[] = $languageId;
        }
        if ($status !== '' && in_array($status, ['active', 'archived'], true)) {
            $sql .= ' AND r.status = ?';
            $params[] = $status;
        }

        $sql .= ' ORDER BY r.created_at DESC';
        if ($limit !== null) {
            $sql .= ' LIMIT ' . max(1, $limit) . ' OFFSET ' . max(0, $offset);
        }
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    public function getStatsForAdmin(): array
    {
        $totals = $this->db->query(
            'SELECT
                (SELECT COUNT(*) FROM users) AS total_users,
                (SELECT COUNT(*) FROM users WHERE status = "active") AS active_users,
                (SELECT COUNT(*) FROM rooms) AS total_rooms,
                (SELECT COUNT(*) FROM rooms WHERE visibility = "public") AS public_rooms,
                (SELECT COUNT(*) FROM snapshots) AS total_snapshots,
                (SELECT COUNT(*) FROM invitations WHERE status = "pending") AS pending_invitations'
        )->fetch();

        $byLanguage = $this->db->query(
            'SELECT l.name, l.badge_color, COUNT(r.id) AS total
             FROM languages l
             LEFT JOIN rooms r ON r.language_id = l.id
             GROUP BY l.id, l.name, l.badge_color
             ORDER BY total DESC'
        )->fetchAll();

        $dailyRows = $this->db->query(
            'SELECT DATE(created_at) AS day_date, COUNT(*) AS total
             FROM rooms
             WHERE created_at >= DATE_SUB(CURDATE(), INTERVAL 6 DAY)
             GROUP BY DATE(created_at)
             ORDER BY day_date ASC'
        )->fetchAll();

        $dailyMap = [];
        foreach ($dailyRows as $dr) {
            $dailyMap[$dr['day_date']] = (int)$dr['total'];
        }
        $dailyChart = [];
        for ($i = 6; $i >= 0; $i--) {
            $d = date('Y-m-d', strtotime("-{$i} days"));
            $dailyChart[] = [
                'date' => date('d/m', strtotime($d)),
                'total' => $dailyMap[$d] ?? 0,
            ];
        }

        $topRooms = $this->db->query(
            'SELECT r.room_code, r.title, r.visibility, l.name AS language_name, u.full_name AS owner_name,
                    (SELECT COUNT(*) FROM room_members rm WHERE rm.room_id = r.id) AS member_count,
                    (SELECT COUNT(*) FROM snapshots s WHERE s.room_id = r.id) AS snapshot_count
             FROM rooms r
             INNER JOIN languages l ON l.id = r.language_id
             INNER JOIN users u ON u.id = r.owner_id
             ORDER BY snapshot_count DESC, member_count DESC
             LIMIT 5'
        )->fetchAll();

        return [
            'totals' => $totals ?: [],
            'by_language' => $byLanguage,
            'daily_rooms' => $dailyChart,
            'top_rooms' => $topRooms,
        ];
    }
}
