<?php
/**
 * Model Language: Quan ly danh muc ngon ngu lap trinh ho tro CodeMirror
 */
class Language
{
    private PDO $db;

    public function __construct()
    {
        $this->db = Database::getConnection();
    }

    public function all(): array
    {
        return $this->db->query('SELECT * FROM languages ORDER BY name ASC')->fetchAll();
    }

    public function allWithRoomCounts(): array
    {
        return $this->db->query(
            'SELECT l.*, COUNT(r.id) AS room_count
             FROM languages l
             LEFT JOIN rooms r ON r.language_id = l.id
             GROUP BY l.id
             ORDER BY room_count DESC, l.name ASC'
        )->fetchAll();
    }

    public function findById(int $id): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM languages WHERE id = ? LIMIT 1');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    public function create(string $name, string $slug, string $codemirrorMode, string $fileExt, string $badgeColor): int
    {
        $stmt = $this->db->prepare(
            'INSERT INTO languages (name, slug, codemirror_mode, file_ext, badge_color)
             VALUES (?, ?, ?, ?, ?)'
        );
        $stmt->execute([trim($name), trim($slug), trim($codemirrorMode), trim($fileExt), trim($badgeColor)]);
        return (int)$this->db->lastInsertId();
    }

    public function update(int $id, string $name, string $slug, string $codemirrorMode, string $fileExt, string $badgeColor): bool
    {
        $stmt = $this->db->prepare(
            'UPDATE languages
             SET name = ?, slug = ?, codemirror_mode = ?, file_ext = ?, badge_color = ?
             WHERE id = ?'
        );
        return $stmt->execute([trim($name), trim($slug), trim($codemirrorMode), trim($fileExt), trim($badgeColor), $id]);
    }

    public function delete(int $id): bool
    {
        $stmt = $this->db->prepare('DELETE FROM languages WHERE id = ?');
        return $stmt->execute([$id]);
    }
}
