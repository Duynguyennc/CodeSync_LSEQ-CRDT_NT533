<?php
/**
 * Model Snapshot: Quan ly lich su phien ban ma nguon cua moi phong
 */
class Snapshot
{
    private PDO $db;

    public function __construct()
    {
        $this->db = Database::getConnection();
    }

    public function create(int $roomId, int $userId, string $label, string $content, ?int $fileId = null): int
    {
        $charCount = mb_strlen($content, 'UTF-8');
        $stmt = $this->db->prepare(
            'INSERT INTO snapshots (room_id, file_id, created_by, version_label, content, char_count)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([$roomId, $fileId, $userId, trim($label), $content, $charCount]);

        $newId = (int)$this->db->lastInsertId();

        // Cap nhat updated_at cua phong
        $upd = $this->db->prepare('UPDATE rooms SET updated_at = NOW() WHERE id = ?');
        $upd->execute([$roomId]);

        return $newId;
    }

    public function listByRoom(int $roomId): array
    {
        $stmt = $this->db->prepare(
            'SELECT s.id, s.room_id, s.file_id, s.created_by, s.version_label, s.char_count, s.created_at,
                    u.full_name AS author_name
             FROM snapshots s
             INNER JOIN users u ON u.id = s.created_by
             WHERE s.room_id = ?
             ORDER BY s.created_at DESC, s.id DESC'
        );
        $stmt->execute([$roomId]);
        return $stmt->fetchAll();
    }

    public function findById(int $id): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT s.*, u.full_name AS author_name
             FROM snapshots s
             INNER JOIN users u ON u.id = s.created_by
             WHERE s.id = ? LIMIT 1'
        );
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    public function getLatestByRoom(int $roomId): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT s.*, u.full_name AS author_name
             FROM snapshots s
             INNER JOIN users u ON u.id = s.created_by
             WHERE s.room_id = ?
             ORDER BY s.created_at DESC, s.id DESC
             LIMIT 1'
        );
        $stmt->execute([$roomId]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    public function delete(int $id): bool
    {
        $stmt = $this->db->prepare('DELETE FROM snapshots WHERE id = ?');
        return $stmt->execute([$id]);
    }
}
