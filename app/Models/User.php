<?php
/**
 * Model User: Quan ly nguoi dung, tim kiem, autocomplete va khoi phuc mat khau
 */
class User
{
    private PDO $db;

    public function __construct()
    {
        $this->db = Database::getConnection();
    }

    public function findById(int $id): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT u.*, r.name AS role_name
             FROM users u
             INNER JOIN roles r ON r.id = u.role_id
             WHERE u.id = ? LIMIT 1'
        );
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    public function findByEmail(string $email): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT u.*, r.name AS role_name
             FROM users u
             INNER JOIN roles r ON r.id = u.role_id
             WHERE u.email = ? LIMIT 1'
        );
        $stmt->execute([trim($email)]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    public function findByResetToken(string $token): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT u.*, r.name AS role_name
             FROM users u
             INNER JOIN roles r ON r.id = u.role_id
             WHERE u.reset_token = ? AND u.reset_expires_at > NOW()
             LIMIT 1'
        );
        $stmt->execute([$token]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    public function create(string $fullName, string $email, string $password, int $roleId = 2): int
    {
        $hash = password_hash($password, PASSWORD_BCRYPT);
        $stmt = $this->db->prepare(
            'INSERT INTO users (role_id, full_name, email, password_hash, status)
             VALUES (?, ?, ?, ?, "active")'
        );
        $stmt->execute([$roleId, trim($fullName), trim($email), $hash]);
        return (int)$this->db->lastInsertId();
    }

    public function update(int $id, string $fullName, string $email, int $roleId, string $status): bool
    {
        $stmt = $this->db->prepare(
            'UPDATE users SET full_name = ?, email = ?, role_id = ?, status = ? WHERE id = ?'
        );
        return $stmt->execute([trim($fullName), trim($email), $roleId, $status, $id]);
    }

    public function updateStatus(int $id, string $status): bool
    {
        $stmt = $this->db->prepare('UPDATE users SET status = ? WHERE id = ?');
        return $stmt->execute([$status, $id]);
    }

    public function updateRole(int $id, int $roleId): bool
    {
        $stmt = $this->db->prepare('UPDATE users SET role_id = ? WHERE id = ?');
        return $stmt->execute([$roleId, $id]);
    }

    public function delete(int $id): bool
    {
        $stmt = $this->db->prepare('DELETE FROM users WHERE id = ?');
        return $stmt->execute([$id]);
    }

    public function setResetToken(int $id, string $token, string $expiresAt): bool
    {
        $stmt = $this->db->prepare(
            'UPDATE users SET reset_token = ?, reset_expires_at = ? WHERE id = ?'
        );
        return $stmt->execute([$token, $expiresAt, $id]);
    }

    public function resetPassword(int $id, string $newPassword): bool
    {
        $hash = password_hash($newPassword, PASSWORD_BCRYPT);
        $stmt = $this->db->prepare(
            'UPDATE users SET password_hash = ?, reset_token = NULL, reset_expires_at = NULL WHERE id = ?'
        );
        return $stmt->execute([$hash, $id]);
    }

    public function countSearch(string $keyword = '', ?int $roleId = null, string $status = ''): int
    {
        $sql = 'SELECT COUNT(*) FROM users u WHERE 1=1';
        $params = [];

        if ($keyword !== '') {
            $sql .= ' AND (u.full_name LIKE ? OR u.email LIKE ?)';
            $like = '%' . $keyword . '%';
            $params[] = $like;
            $params[] = $like;
        }
        if ($roleId !== null && $roleId > 0) {
            $sql .= ' AND u.role_id = ?';
            $params[] = $roleId;
        }
        if ($status !== '' && in_array($status, ['active', 'locked'], true)) {
            $sql .= ' AND u.status = ?';
            $params[] = $status;
        }

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        return (int)$stmt->fetchColumn();
    }

    public function search(
        string $keyword = '',
        ?int $roleId = null,
        string $status = '',
        ?int $limit = null,
        int $offset = 0
    ): array {
        $sql = 'SELECT u.id, u.role_id, r.name AS role_name, u.full_name, u.email, u.status, u.created_at,
                       (SELECT COUNT(*) FROM rooms rm WHERE rm.owner_id = u.id) AS owned_rooms_count
                FROM users u
                INNER JOIN roles r ON r.id = u.role_id
                WHERE 1=1';
        $params = [];

        if ($keyword !== '') {
            $sql .= ' AND (u.full_name LIKE ? OR u.email LIKE ?)';
            $like = '%' . $keyword . '%';
            $params[] = $like;
            $params[] = $like;
        }
        if ($roleId !== null && $roleId > 0) {
            $sql .= ' AND u.role_id = ?';
            $params[] = $roleId;
        }
        if ($status !== '' && in_array($status, ['active', 'locked'], true)) {
            $sql .= ' AND u.status = ?';
            $params[] = $status;
        }

        $sql .= ' ORDER BY u.created_at DESC';
        if ($limit !== null) {
            $sql .= ' LIMIT ' . max(1, $limit) . ' OFFSET ' . max(0, $offset);
        }
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    public function searchEmailAutocomplete(string $query, ?int $excludeRoomId = null): array
    {
        $like = '%' . trim($query) . '%';
        if ($excludeRoomId !== null && $excludeRoomId > 0) {
            $stmt = $this->db->prepare(
                'SELECT u.id, u.full_name, u.email
                 FROM users u
                 WHERE u.status = "active"
                   AND (u.email LIKE ? OR u.full_name LIKE ?)
                   AND u.id NOT IN (SELECT user_id FROM room_members WHERE room_id = ?)
                 ORDER BY u.full_name ASC
                 LIMIT 8'
            );
            $stmt->execute([$like, $like, $excludeRoomId]);
        } else {
            $stmt = $this->db->prepare(
                'SELECT u.id, u.full_name, u.email
                 FROM users u
                 WHERE u.status = "active" AND (u.email LIKE ? OR u.full_name LIKE ?)
                 ORDER BY u.full_name ASC
                 LIMIT 8'
            );
            $stmt->execute([$like, $like]);
        }
        return $stmt->fetchAll();
    }

    public function countStats(): array
    {
        $row = $this->db->query(
            'SELECT COUNT(*) AS total_users,
                    SUM(CASE WHEN status = "active" THEN 1 ELSE 0 END) AS active_users,
                    SUM(CASE WHEN status = "locked" THEN 1 ELSE 0 END) AS locked_users
             FROM users'
        )->fetch();
        return $row ?: ['total_users' => 0, 'active_users' => 0, 'locked_users' => 0];
    }
}
