-- =====================================================================
-- CodeSync Database Schema (MySQL 8.0+ / InnoDB / utf8mb4 / Chuan 3NF)
-- Do an thuc hanh IS207 - Phat trien ung dung Web (UIT)
-- =====================================================================

CREATE DATABASE IF NOT EXISTS `codesync_db`
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

USE `codesync_db`;

SET FOREIGN_KEY_CHECKS = 0;
DROP TABLE IF EXISTS `invitations`;
DROP TABLE IF EXISTS `snapshots`;
DROP TABLE IF EXISTS `room_files`;
DROP TABLE IF EXISTS `room_members`;
DROP TABLE IF EXISTS `rooms`;
DROP TABLE IF EXISTS `languages`;
DROP TABLE IF EXISTS `users`;
DROP TABLE IF EXISTS `roles`;
SET FOREIGN_KEY_CHECKS = 1;

-- 1. Bang roles (Vai tro he thong)
CREATE TABLE `roles` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `name` VARCHAR(30) NOT NULL,
  `description` VARCHAR(150) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_roles_name` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2. Bang users (Nguoi dung)
CREATE TABLE `users` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `role_id` INT UNSIGNED NOT NULL,
  `full_name` VARCHAR(100) NOT NULL,
  `email` VARCHAR(150) NOT NULL,
  `password_hash` VARCHAR(255) NOT NULL,
  `status` ENUM('active', 'locked') NOT NULL DEFAULT 'active',
  `reset_token` VARCHAR(64) DEFAULT NULL,
  `reset_expires_at` DATETIME DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_users_email` (`email`),
  KEY `idx_users_role` (`role_id`),
  KEY `idx_users_reset_token` (`reset_token`),
  CONSTRAINT `fk_users_role` FOREIGN KEY (`role_id`) REFERENCES `roles` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3. Bang languages (Ngon ngu lap trinh ho tro CodeMirror)
CREATE TABLE `languages` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `name` VARCHAR(50) NOT NULL,
  `slug` VARCHAR(30) NOT NULL,
  `codemirror_mode` VARCHAR(60) NOT NULL,
  `file_ext` VARCHAR(15) NOT NULL,
  `badge_color` VARCHAR(20) NOT NULL DEFAULT '#0d6efd',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_languages_name` (`name`),
  UNIQUE KEY `uq_languages_slug` (`slug`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 4. Bang rooms (Phong soan thao ma nguon cong tac)
CREATE TABLE `rooms` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `room_code` CHAR(12) NOT NULL,
  `title` VARCHAR(150) NOT NULL,
  `description` TEXT DEFAULT NULL,
  `language_id` INT UNSIGNED NOT NULL,
  `owner_id` INT UNSIGNED NOT NULL,
  `visibility` ENUM('private', 'public') NOT NULL DEFAULT 'private',
  `status` ENUM('active', 'archived') NOT NULL DEFAULT 'active',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_rooms_code` (`room_code`),
  KEY `idx_rooms_language` (`language_id`),
  KEY `idx_rooms_owner` (`owner_id`),
  KEY `idx_rooms_visibility_status` (`visibility`, `status`),
  CONSTRAINT `fk_rooms_language` FOREIGN KEY (`language_id`) REFERENCES `languages` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_rooms_owner` FOREIGN KEY (`owner_id`) REFERENCES `users` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 5. Bang room_members (Phan quyen thanh vien theo tung phong)
CREATE TABLE `room_members` (
  `room_id` INT UNSIGNED NOT NULL,
  `user_id` INT UNSIGNED NOT NULL,
  `permission` ENUM('owner', 'editor', 'viewer') NOT NULL DEFAULT 'editor',
  `joined_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`room_id`, `user_id`),
  KEY `idx_rm_user` (`user_id`),
  CONSTRAINT `fk_rm_room` FOREIGN KEY (`room_id`) REFERENCES `rooms` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_rm_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 6. Bang room_files (Cay thu muc & nhieu file kieu VS Code Explorer trong moi phong)
CREATE TABLE `room_files` (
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

-- 7. Bang snapshots (Lich su phien ban ma nguon)
CREATE TABLE `snapshots` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `room_id` INT UNSIGNED NOT NULL,
  `file_id` INT UNSIGNED DEFAULT NULL,
  `created_by` INT UNSIGNED NOT NULL,
  `version_label` VARCHAR(100) NOT NULL,
  `content` LONGTEXT NOT NULL,
  `char_count` INT UNSIGNED NOT NULL DEFAULT 0,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_snapshots_room_created` (`room_id`, `created_at`),
  KEY `idx_snapshots_file` (`file_id`),
  CONSTRAINT `fk_snapshots_room` FOREIGN KEY (`room_id`) REFERENCES `rooms` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_snapshots_file` FOREIGN KEY (`file_id`) REFERENCES `room_files` (`id`) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_snapshots_user` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 8. Bang invitations (Loi moi cong tac qua email)
CREATE TABLE `invitations` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `room_id` INT UNSIGNED NOT NULL,
  `inviter_id` INT UNSIGNED NOT NULL,
  `invitee_email` VARCHAR(150) NOT NULL,
  `permission` ENUM('editor', 'viewer') NOT NULL DEFAULT 'editor',
  `token` VARCHAR(64) NOT NULL,
  `status` ENUM('pending', 'accepted', 'expired') NOT NULL DEFAULT 'pending',
  `expires_at` DATETIME NOT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_invitations_token` (`token`),
  KEY `idx_inv_room` (`room_id`),
  KEY `idx_inv_email` (`invitee_email`),
  CONSTRAINT `fk_inv_room` FOREIGN KEY (`room_id`) REFERENCES `rooms` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_inv_inviter` FOREIGN KEY (`inviter_id`) REFERENCES `users` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =====================================================================
-- DU LIEU MAU (SEED DATA) - Mat khau tat ca tai khoan: 123456
-- =====================================================================

INSERT INTO `roles` (`id`, `name`, `description`) VALUES
  (1, 'admin', 'Quan tri vien toan he thong'),
  (2, 'user', 'Thanh vien tao va cong tac phong code');

INSERT INTO `users` (`id`, `role_id`, `full_name`, `email`, `password_hash`, `status`, `created_at`) VALUES
  (1, 1, 'Quản trị viên Hệ thống', 'admin@codesync.uit.edu.vn', '$2y$10$7vX0f/ilQg1.JhJz1niwOea9/uiricTvZUApFI.NcR4WUWsPb8LXO', 'active', DATE_SUB(NOW(), INTERVAL 10 DAY)),
  (2, 2, 'Nguyễn Đức Duy', 'duynd@codesync.uit.edu.vn', '$2y$10$7vX0f/ilQg1.JhJz1niwOea9/uiricTvZUApFI.NcR4WUWsPb8LXO', 'active', DATE_SUB(NOW(), INTERVAL 8 DAY)),
  (3, 2, 'Đinh Nguyễn Tường Duy', 'duydnt@codesync.uit.edu.vn', '$2y$10$7vX0f/ilQg1.JhJz1niwOea9/uiricTvZUApFI.NcR4WUWsPb8LXO', 'active', DATE_SUB(NOW(), INTERVAL 7 DAY)),
  (4, 2, 'Trần Minh Khoa', 'sinhvien@codesync.uit.edu.vn', '$2y$10$7vX0f/ilQg1.JhJz1niwOea9/uiricTvZUApFI.NcR4WUWsPb8LXO', 'active', DATE_SUB(NOW(), INTERVAL 5 DAY));

INSERT INTO `languages` (`id`, `name`, `slug`, `codemirror_mode`, `file_ext`, `badge_color`) VALUES
  (1, 'Python', 'python', 'python', '.py', '#3776ab'),
  (2, 'JavaScript', 'javascript', 'javascript', '.js', '#d97706'),
  (3, 'PHP', 'php', 'application/x-httpd-php', '.php', '#4f5b93'),
  (4, 'C++', 'cpp', 'text/x-c++src', '.cpp', '#00599c'),
  (5, 'SQL', 'sql', 'text/x-sql', '.sql', '#0d9488'),
  (6, 'HTML/CSS', 'html', 'htmlmixed', '.html', '#e34c26');

INSERT INTO `rooms` (`id`, `room_code`, `title`, `description`, `language_id`, `owner_id`, `visibility`, `status`, `created_at`, `updated_at`) VALUES
  (1, 'lseq-crdt-01', 'Sequence CRDT LSEQ Core (Python)', 'Minh họa thuật toán cấp phát tọa độ Boundary+ và Tombstone trong đồ án Hệ tính toán phân bố NT533.', 1, 2, 'public', 'active', DATE_SUB(NOW(), INTERVAL 6 DAY), NOW()),
  (2, 'php-auth-02', 'Xác thực Session & Cookie An toàn (PHP)', 'Mẫu cấu hình session_set_cookie_params với HttpOnly, Secure, SameSite=Lax cho IS207.', 3, 2, 'public', 'active', DATE_SUB(NOW(), INTERVAL 5 DAY), NOW()),
  (3, 'js-ws-03', 'Client WebSocket & CRDT Diff Engine', 'Xử lý gói tin insert/delete thời gian thực và bảo toàn vị trí con trỏ trên trình duyệt.', 2, 3, 'public', 'active', DATE_SUB(NOW(), INTERVAL 4 DAY), NOW()),
  (4, 'sql-3nf-04', 'Truy vấn Thống kê CSDL Chuẩn 3NF', 'Các câu lệnh SQL thống kê số phòng theo ngày, phân bổ ngôn ngữ và lượt Snapshot.', 5, 3, 'public', 'active', DATE_SUB(NOW(), INTERVAL 2 DAY), NOW()),
  (5, 'cpp-algo-05', 'Ôn tập Cấu trúc Dữ liệu Cây & Đồ thị', 'Phòng học nhóm nội bộ cài đặt thuật toán Dijkstra và Segment Tree.', 4, 2, 'private', 'active', DATE_SUB(NOW(), INTERVAL 1 DAY), NOW()),
  (6, 'ui-grid-06', 'Layout Bootstrap 5 Responsive Landing', 'Thiết kế giao diện trang chủ và bảng điều khiển thân thiện đa thiết bị.', 6, 4, 'public', 'active', NOW(), NOW());

INSERT INTO `room_members` (`room_id`, `user_id`, `permission`, `joined_at`) VALUES
  (1, 2, 'owner', DATE_SUB(NOW(), INTERVAL 6 DAY)),
  (1, 3, 'editor', DATE_SUB(NOW(), INTERVAL 5 DAY)),
  (1, 4, 'viewer', DATE_SUB(NOW(), INTERVAL 4 DAY)),
  (2, 2, 'owner', DATE_SUB(NOW(), INTERVAL 5 DAY)),
  (2, 3, 'editor', DATE_SUB(NOW(), INTERVAL 4 DAY)),
  (3, 3, 'owner', DATE_SUB(NOW(), INTERVAL 4 DAY)),
  (3, 2, 'editor', DATE_SUB(NOW(), INTERVAL 3 DAY)),
  (4, 3, 'owner', DATE_SUB(NOW(), INTERVAL 2 DAY)),
  (4, 2, 'viewer', DATE_SUB(NOW(), INTERVAL 1 DAY)),
  (5, 2, 'owner', DATE_SUB(NOW(), INTERVAL 1 DAY)),
  (5, 3, 'editor', DATE_SUB(NOW(), INTERVAL 1 DAY)),
  (6, 4, 'owner', NOW());

INSERT INTO `snapshots` (`room_id`, `created_by`, `version_label`, `content`, `char_count`, `created_at`) VALUES
  (1, 2, 'v1.0 - Khởi tạo thuật toán LSEQ',
'# LSEQ CRDT - Boundary+ Allocation Demo\nclass Atom:\n    def __init__(self, pos, site_id, clock, value):\n        self.pos = pos\n        self.site_id = site_id\n        self.clock = clock\n        self.value = value\n        self.is_deleted = False\n\ndef greet_collaborators():\n    print("Chào mừng đến với phòng cộng tác CodeSync!")\n\ngreet_collaborators()\n', 332, DATE_SUB(NOW(), INTERVAL 5 DAY)),
  (1, 3, 'v1.1 - Bổ sung hàm so sánh thứ tự toàn phần',
'# LSEQ CRDT - Boundary+ Allocation Demo\nclass Atom:\n    def __init__(self, pos, site_id, clock, value):\n        self.pos = pos\n        self.site_id = site_id\n        self.clock = clock\n        self.value = value\n        self.is_deleted = False\n\n    def __lt__(self, other):\n        return (self.pos, self.site_id, self.clock) < (other.pos, other.site_id, other.clock)\n\ndef greet_collaborators():\n    print("Chào mừng đến với phòng cộng tác CodeSync!")\n\ngreet_collaborators()\n', 452, DATE_SUB(NOW(), INTERVAL 2 DAY)),
  (2, 2, 'v1.0 - Cấu hình Session Cookie chuẩn IS207',
'<?php\nsession_set_cookie_params([\n    "lifetime" => 86400,\n    "path"     => "/",\n    "httponly" => true,\n    "secure"   => false,\n    "samesite" => "Lax"\n]);\nsession_start();\nsession_regenerate_id(true);\n\n$_SESSION["user_id"] = 2;\n$_SESSION["role"] = "user";\necho "Phiên làm việc an toàn đã sẵn sàng!";\n', 325, DATE_SUB(NOW(), INTERVAL 4 DAY)),
  (3, 3, 'v1.0 - Khởi tạo Client Diff & WebSocket',
'const ws = new WebSocket("ws://127.0.0.1:8765/ws?token=DEMO_JWT");\nws.onopen = () => {\n  console.log("Đã kết nối Dumb Relay Server!");\n  ws.send(JSON.stringify({ relay_cmd: "sync", from_offset: 0 }));\n};\n', 202, DATE_SUB(NOW(), INTERVAL 3 DAY)),
  (4, 3, 'v1.0 - Query thống kê ngôn ngữ',
'SELECT l.name AS language_name, COUNT(r.id) AS total_rooms\nFROM languages l\nLEFT JOIN rooms r ON r.language_id = l.id\nGROUP BY l.id, l.name\nORDER BY total_rooms DESC;\n', 165, DATE_SUB(NOW(), INTERVAL 2 DAY)),
  (5, 2, 'v1.0 - Khung BFS/DFS cơ bản',
'#include <iostream>\n#include <vector>\nusing namespace std;\n\nint main() {\n    cout << "CodeSync Private Study Room" << endl;\n    return 0;\n}\n', 142, DATE_SUB(NOW(), INTERVAL 1 DAY)),
  (6, 4, 'v1.0 - Card Bootstrap 5',
'<div class="card shadow-sm p-4">\n  <h5 class="fw-bold">CodeSync Workspace</h5>\n  <p class="text-muted mb-0">Soạn thảo mã nguồn cộng tác thời gian thực.</p>\n</div>\n', 161, NOW());

INSERT INTO `invitations` (`room_id`, `inviter_id`, `invitee_email`, `permission`, `token`, `status`, `expires_at`, `created_at`) VALUES
  (5, 2, 'sinhvien@codesync.uit.edu.vn', 'viewer', 'demo_invite_token_abc1234567890abcdef1234567890abcdef123456789012', 'pending', DATE_ADD(NOW(), INTERVAL 7 DAY), NOW());
