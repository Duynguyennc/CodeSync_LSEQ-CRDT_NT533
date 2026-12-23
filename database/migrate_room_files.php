<?php
/**
 * Non-destructive, idempotent migration:
 * - Creates `room_files` table (hierarchical folder/file tree per room)
 * - Adds nullable `file_id` column + FK on `snapshots` if missing
 *
 * Run: C:\xampp\php\php.exe database\migrate_room_files.php
 */

require_once dirname(__DIR__) . '/config/config.php';
require_once APP_PATH . '/Core/Database.php';

try {
    $pdo = Database::getConnection();

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `room_files` (
          `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
          `room_id` INT UNSIGNED NOT NULL,
          `parent_id` INT UNSIGNED DEFAULT NULL,
          `name` VARCHAR(120) NOT NULL,
          `node_type` ENUM('folder', 'file') NOT NULL DEFAULT 'file',
          `language_id` INT UNSIGNED DEFAULT NULL,
          `content` LONGTEXT DEFAULT NULL,
          `created_by` INT UNSIGNED DEFAULT NULL,
          `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
          `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
          PRIMARY KEY (`id`),
          KEY `idx_rf_room_parent` (`room_id`, `parent_id`),
          KEY `idx_rf_language` (`language_id`),
          CONSTRAINT `fk_rf_room` FOREIGN KEY (`room_id`) REFERENCES `rooms` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
          CONSTRAINT `fk_rf_parent` FOREIGN KEY (`parent_id`) REFERENCES `room_files` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
          CONSTRAINT `fk_rf_language` FOREIGN KEY (`language_id`) REFERENCES `languages` (`id`) ON DELETE SET NULL ON UPDATE CASCADE,
          CONSTRAINT `fk_rf_user` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ");
    echo "[OK] Table 'room_files' is ready.\n";

    $colCheck = $pdo->prepare("
        SELECT COUNT(*)
        FROM INFORMATION_SCHEMA.COLUMNS
        WHERE TABLE_SCHEMA = ? AND TABLE_NAME = 'snapshots' AND COLUMN_NAME = 'file_id'
    ");
    $colCheck->execute([DB_NAME]);
    if ((int)$colCheck->fetchColumn() === 0) {
        $pdo->exec("
            ALTER TABLE `snapshots`
              ADD COLUMN `file_id` INT UNSIGNED DEFAULT NULL AFTER `room_id`,
              ADD KEY `idx_snapshots_file` (`file_id`),
              ADD CONSTRAINT `fk_snapshots_file` FOREIGN KEY (`file_id`) REFERENCES `room_files` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
        ");
        echo "[OK] Added column 'snapshots.file_id' with foreign key.\n";
    } else {
        echo "[OK] Column 'snapshots.file_id' already exists.\n";
    }

    $tables = $pdo->query("SHOW TABLES")->fetchAll(PDO::FETCH_COLUMN);
    echo "Current tables (" . count($tables) . "): " . implode(', ', $tables) . "\n";
} catch (PDOException $e) {
    fwrite(STDERR, "[MIGRATION ERROR] " . $e->getMessage() . "\n");
    exit(1);
}
