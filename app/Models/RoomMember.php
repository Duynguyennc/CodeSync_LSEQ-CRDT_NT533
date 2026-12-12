<?php
/**
 * Model RoomMember: Quan ly thanh vien va phan quyen (owner / editor / viewer) trong phong
 */
class RoomMember
{
    private PDO $db;

    public function __construct()
    {
        $this->db = Database::getConnection();
    }

    public function getPermission(int $roomId, int $userId): ?string
    {
        $stmt = $this->db->prepare(
            'SELECT permission FROM room_members WHERE room_id = ? AND user_id = ? LIMIT 1'
        );
        $stmt->execute([$roomId, $userId]);
        $perm = $stmt->fetchColumn();
        return $perm !== false ? (string)$perm : null;
    }

    public function listMembers(int $roomId): array
    {
        $stmt = $this->db->prepare(
            'SELECT rm.room_id, rm.user_id, rm.permission, rm.joined_at,
                    u.full_name, u.email, u.status
             FROM room_members rm
             INNER JOIN users u ON u.id = rm.user_id
             WHERE rm.room_id = ?
             ORDER BY FIELD(rm.permission, "owner", "editor", "viewer"), rm.joined_at ASC'
        );
        $stmt->execute([$roomId]);
        return $stmt->fetchAll();
    }

    public function upsert(int $roomId, int $userId, string $permission): bool
    {
        $stmt = $this->db->prepare(
            'INSERT INTO room_members (room_id, user_id, permission)
             VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE permission = VALUES(permission)'
        );
        return $stmt->execute([$roomId, $userId, $permission]);
    }

    public function remove(int $roomId, int $userId): bool
    {
        $stmt = $this->db->prepare(
            'DELETE FROM room_members WHERE room_id = ? AND user_id = ? AND permission <> "owner"'
        );
        return $stmt->execute([$roomId, $userId]);
    }
}
