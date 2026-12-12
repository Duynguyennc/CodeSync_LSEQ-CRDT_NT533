<?php
/**
 * Model Invitation: Quan ly loi moi cong tac qua email
 */
class Invitation
{
    private PDO $db;

    public function __construct()
    {
        $this->db = Database::getConnection();
    }

    public function create(int $roomId, int $inviterId, string $inviteeEmail, string $permission): array
    {
        $token = bin2hex(random_bytes(24));
        $expiresAt = date('Y-m-d H:i:s', strtotime('+7 days'));

        $stmt = $this->db->prepare(
            'INSERT INTO invitations (room_id, inviter_id, invitee_email, permission, token, status, expires_at)
             VALUES (?, ?, ?, ?, ?, "pending", ?)'
        );
        $stmt->execute([$roomId, $inviterId, trim(strtolower($inviteeEmail)), $permission, $token, $expiresAt]);

        return [
            'id' => (int)$this->db->lastInsertId(),
            'token' => $token,
            'expires_at' => $expiresAt,
        ];
    }

    public function findByToken(string $token): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT i.*, r.room_code, r.title AS room_title, u.full_name AS inviter_name
             FROM invitations i
             INNER JOIN rooms r ON r.id = i.room_id
             INNER JOIN users u ON u.id = i.inviter_id
             WHERE i.token = ?
             LIMIT 1'
        );
        $stmt->execute([trim($token)]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    public function findById(int $id): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT i.*, r.room_code, r.title AS room_title
             FROM invitations i
             INNER JOIN rooms r ON r.id = i.room_id
             WHERE i.id = ?
             LIMIT 1'
        );
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    public function markAccepted(int $id): bool
    {
        $stmt = $this->db->prepare('UPDATE invitations SET status = "accepted" WHERE id = ?');
        return $stmt->execute([$id]);
    }

    public function markExpired(int $id): bool
    {
        $stmt = $this->db->prepare('UPDATE invitations SET status = "expired" WHERE id = ? AND status = "pending"');
        return $stmt->execute([$id]);
    }

    public function listByRoom(int $roomId): array
    {
        $stmt = $this->db->prepare(
            'SELECT i.*, u.full_name AS inviter_name
             FROM invitations i
             INNER JOIN users u ON u.id = i.inviter_id
             WHERE i.room_id = ?
             ORDER BY i.created_at DESC'
        );
        $stmt->execute([$roomId]);
        return $stmt->fetchAll();
    }

    public function listPendingForEmail(string $email): array
    {
        $normalized = strtolower(trim($email));
        if ($normalized === '') {
            return [];
        }
        $stmt = $this->db->prepare(
            'SELECT i.*, r.room_code, r.title AS room_title, r.visibility,
                    l.name AS language_name, l.badge_color,
                    u.full_name AS inviter_name
             FROM invitations i
             INNER JOIN rooms r ON r.id = i.room_id
             INNER JOIN languages l ON l.id = r.language_id
             INNER JOIN users u ON u.id = i.inviter_id
             WHERE LOWER(i.invitee_email) = ?
               AND i.status = "pending"
               AND i.expires_at > NOW()
             ORDER BY i.created_at DESC'
        );
        $stmt->execute([$normalized]);
        return $stmt->fetchAll();
    }

    public function delete(int $id): bool
    {
        $stmt = $this->db->prepare('DELETE FROM invitations WHERE id = ?');
        return $stmt->execute([$id]);
    }
}
