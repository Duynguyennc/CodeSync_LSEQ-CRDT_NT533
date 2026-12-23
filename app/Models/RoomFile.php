<?php
/**
 * Model RoomFile: Quan ly cay thu muc & nhieu file trong moi phong (kieu VS Code Explorer)
 */
class RoomFile
{
    private PDO $db;

    public function __construct()
    {
        $this->db = Database::getConnection();
    }

    public function listByRoom(int $roomId): array
    {
        $stmt = $this->db->prepare(
            'SELECT rf.id, rf.room_id, rf.parent_id, rf.name, rf.node_type, rf.language_id,
                    rf.created_by, rf.created_at, rf.updated_at,
                    l.name AS language_name, l.slug AS language_slug,
                    l.codemirror_mode, l.file_ext, l.badge_color
             FROM room_files rf
             LEFT JOIN languages l ON l.id = rf.language_id
             WHERE rf.room_id = ?
             ORDER BY FIELD(rf.node_type, "folder", "file"), rf.name ASC'
        );
        $stmt->execute([$roomId]);
        return $stmt->fetchAll();
    }

    public function listFilesWithContent(int $roomId): array
    {
        $stmt = $this->db->prepare(
            'SELECT rf.id, rf.room_id, rf.parent_id, rf.name, rf.node_type, rf.language_id,
                    rf.content, rf.updated_at,
                    l.name AS language_name, l.slug AS language_slug,
                    l.codemirror_mode, l.file_ext, l.badge_color
             FROM room_files rf
             LEFT JOIN languages l ON l.id = rf.language_id
             WHERE rf.room_id = ?
             ORDER BY rf.name ASC'
        );
        $stmt->execute([$roomId]);
        $all = $stmt->fetchAll();

        $byId = [];
        foreach ($all as $row) {
            $byId[(int)$row['id']] = $row;
        }

        $files = [];
        foreach ($all as $row) {
            if ($row['node_type'] !== 'file') {
                continue;
            }
            $parts = [$row['name']];
            $parentId = $row['parent_id'] !== null ? (int)$row['parent_id'] : null;
            $guard = 0;
            while ($parentId !== null && isset($byId[$parentId]) && $guard < 32) {
                array_unshift($parts, $byId[$parentId]['name']);
                $parentId = $byId[$parentId]['parent_id'] !== null ? (int)$byId[$parentId]['parent_id'] : null;
                $guard++;
            }
            $row['path'] = implode('/', $parts);
            $files[] = $row;
        }
        return $files;
    }

    public function buildPath(int $fileId): string
    {
        $parts = [];
        $currentId = $fileId;
        $guard = 0;
        while ($currentId > 0 && $guard < 32) {
            $stmt = $this->db->prepare('SELECT parent_id, name FROM room_files WHERE id = ? LIMIT 1');
            $stmt->execute([$currentId]);
            $row = $stmt->fetch();
            if (!$row) {
                break;
            }
            array_unshift($parts, $row['name']);
            $currentId = $row['parent_id'] !== null ? (int)$row['parent_id'] : 0;
            $guard++;
        }
        return implode('/', $parts);
    }

    public function findById(int $id): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT rf.*,
                    l.name AS language_name, l.slug AS language_slug,
                    l.codemirror_mode, l.file_ext, l.badge_color
             FROM room_files rf
             LEFT JOIN languages l ON l.id = rf.language_id
             WHERE rf.id = ?
             LIMIT 1'
        );
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    public function existsSibling(int $roomId, ?int $parentId, string $name, ?int $excludeId = null): bool
    {
        if ($parentId === null) {
            $sql = 'SELECT COUNT(*) FROM room_files WHERE room_id = ? AND parent_id IS NULL AND LOWER(name) = LOWER(?)';
            $params = [$roomId, trim($name)];
        } else {
            $sql = 'SELECT COUNT(*) FROM room_files WHERE room_id = ? AND parent_id = ? AND LOWER(name) = LOWER(?)';
            $params = [$roomId, $parentId, trim($name)];
        }

        if ($excludeId !== null && $excludeId > 0) {
            $sql .= ' AND id <> ?';
            $params[] = $excludeId;
        }

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        return (int)$stmt->fetchColumn() > 0;
    }

    public function findSibling(int $roomId, ?int $parentId, string $name, string $nodeType): ?array
    {
        if ($parentId === null) {
            $stmt = $this->db->prepare(
                'SELECT * FROM room_files
                 WHERE room_id = ? AND parent_id IS NULL AND LOWER(name) = LOWER(?) AND node_type = ?
                 LIMIT 1'
            );
            $stmt->execute([$roomId, trim($name), $nodeType]);
        } else {
            $stmt = $this->db->prepare(
                'SELECT * FROM room_files
                 WHERE room_id = ? AND parent_id = ? AND LOWER(name) = LOWER(?) AND node_type = ?
                 LIMIT 1'
            );
            $stmt->execute([$roomId, $parentId, trim($name), $nodeType]);
        }
        $row = $stmt->fetch();
        return $row ?: null;
    }

    public function createNode(
        int $roomId,
        ?int $parentId,
        string $name,
        string $nodeType,
        ?int $languageId,
        ?string $content,
        ?int $createdBy
    ): int {
        $stmt = $this->db->prepare(
            'INSERT INTO room_files (room_id, parent_id, name, node_type, language_id, content, created_by)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $roomId,
            $parentId,
            trim($name),
            $nodeType === 'folder' ? 'folder' : 'file',
            $nodeType === 'folder' ? null : $languageId,
            $nodeType === 'folder' ? null : ($content ?? ''),
            $createdBy,
        ]);

        $newId = (int)$this->db->lastInsertId();

        $upd = $this->db->prepare('UPDATE rooms SET updated_at = NOW() WHERE id = ?');
        $upd->execute([$roomId]);

        return $newId;
    }

    public function updateContent(int $id, string $content): bool
    {
        $stmt = $this->db->prepare('UPDATE room_files SET content = ?, updated_at = NOW() WHERE id = ? AND node_type = "file"');
        return $stmt->execute([$content, $id]);
    }

    public function rename(int $id, string $newName, ?int $languageId = null, bool $updateLanguage = false): bool
    {
        if ($updateLanguage) {
            $stmt = $this->db->prepare('UPDATE room_files SET name = ?, language_id = ?, updated_at = NOW() WHERE id = ?');
            return $stmt->execute([trim($newName), $languageId, $id]);
        }
        $stmt = $this->db->prepare('UPDATE room_files SET name = ?, updated_at = NOW() WHERE id = ?');
        return $stmt->execute([trim($newName), $id]);
    }

    public function delete(int $id): bool
    {
        $stmt = $this->db->prepare('DELETE FROM room_files WHERE id = ?');
        return $stmt->execute([$id]);
    }

    public function countFilesInRoom(int $roomId): int
    {
        $stmt = $this->db->prepare('SELECT COUNT(*) FROM room_files WHERE room_id = ? AND node_type = "file"');
        $stmt->execute([$roomId]);
        return (int)$stmt->fetchColumn();
    }

    public static function detectLanguageByFilename(string $filename, array $languages): ?array
    {
        $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        if ($ext === '') {
            return null;
        }
        $dotExt = '.' . $ext;
        $aliasMap = [
            '.htm' => '.html',
            '.css' => '.html',
            '.c' => '.cpp',
            '.cc' => '.cpp',
            '.cxx' => '.cpp',
            '.h' => '.cpp',
            '.hpp' => '.cpp',
            '.ts' => '.js',
            '.mjs' => '.js',
            '.cjs' => '.js',
            '.jsx' => '.js',
            '.tsx' => '.js',
            '.json' => '.js',
            '.phtml' => '.php',
        ];
        $mappedExt = $aliasMap[$dotExt] ?? $dotExt;

        foreach ($languages as $lang) {
            $langExt = strtolower((string)($lang['file_ext'] ?? ''));
            if ($langExt === $dotExt || $langExt === $mappedExt) {
                return $lang;
            }
        }
        return null;
    }

    public function ensureDefaultFile(array $room, string $initialCode): array
    {
        $roomId = (int)$room['id'];
        $existing = $this->listByRoom($roomId);
        foreach ($existing as $node) {
            if ($node['node_type'] === 'file') {
                return $this->findById((int)$node['id']);
            }
        }

        $defaultName = 'main' . ($room['file_ext'] ?? '.txt');
        $id = $this->createNode(
            $roomId,
            null,
            $defaultName,
            'file',
            (int)$room['language_id'],
            $initialCode,
            (int)$room['owner_id']
        );
        return $this->findById($id);
    }

    public static function isValidNodeName(string $name): bool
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

    public function importBatch(
        int $roomId,
        ?int $baseParentId,
        array $rawFiles,
        int $defaultLanguageId,
        array $languages,
        ?int $userId
    ): array {
        $skipDirs = ['node_modules', '.git', '__pycache__', 'vendor', 'dist', 'build', '.vscode', '.idea', '.next'];
        $slice = array_slice($rawFiles, 0, 60);

        $createdCount = 0;
        $updatedCount = 0;
        $skippedCount = 0;
        $firstFileId = null;
        $firstFileName = null;
        $firstFileContent = null;

        foreach ($slice as $item) {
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
                if (!self::isValidNodeName($seg)) {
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
                $existingFolder = $this->findSibling($roomId, $currentParentId, $folderName, 'folder');
                if ($existingFolder) {
                    $currentParentId = (int)$existingFolder['id'];
                } else {
                    $currentParentId = $this->createNode($roomId, $currentParentId, $folderName, 'folder', null, null, $userId);
                }
            }

            $existingFile = $this->findSibling($roomId, $currentParentId, $fileName, 'file');
            if ($existingFile) {
                $this->updateContent((int)$existingFile['id'], $content);
                $updatedCount++;
                if ($firstFileId === null) {
                    $firstFileId = (int)$existingFile['id'];
                    $firstFileName = $fileName;
                    $firstFileContent = $content;
                }
            } else {
                $detected = self::detectLanguageByFilename($fileName, $languages);
                $langId = $detected ? (int)$detected['id'] : $defaultLanguageId;
                $newId = $this->createNode($roomId, $currentParentId, $fileName, 'file', $langId, $content, $userId);
                $createdCount++;
                if ($firstFileId === null) {
                    $firstFileId = $newId;
                    $firstFileName = $fileName;
                    $firstFileContent = $content;
                }
            }
        }

        return [
            'created' => $createdCount,
            'updated' => $updatedCount,
            'skipped' => $skippedCount,
            'first_file_id' => $firstFileId,
            'first_file_name' => $firstFileName,
            'first_file_content' => $firstFileContent,
        ];
    }
}
