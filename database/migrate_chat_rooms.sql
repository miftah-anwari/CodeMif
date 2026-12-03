-- Chat grup sekolah + chat pribadi (siswa/admin/antar pengguna dalam satu sekolah).
-- Jalankan SETELAH database/migrate_chat.sql pada database yang sudah dipilih.
-- Aman dijalankan ulang: tabel memakai IF NOT EXISTS dan pemindahan data hanya dilakukan sekali.

CREATE TABLE IF NOT EXISTS `chat_rooms` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `school_id` INT UNSIGNED NOT NULL,
  `room_key` VARCHAR(60) NOT NULL,
  `kind` ENUM('group','direct') NOT NULL,
  `title` VARCHAR(120) NULL,
  `last_message_at` DATETIME NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_chat_room_key` (`school_id`, `room_key`),
  KEY `idx_chat_room_activity` (`school_id`, `last_message_at`),
  CONSTRAINT `fk_chat_room_school` FOREIGN KEY (`school_id`) REFERENCES `schools` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `chat_room_members` (
  `room_id` INT UNSIGNED NOT NULL,
  `user_id` INT UNSIGNED NOT NULL,
  `last_read_id` BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `cleared_before_id` BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `joined_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`room_id`, `user_id`),
  KEY `idx_chat_member_user` (`user_id`),
  CONSTRAINT `fk_chat_member_room` FOREIGN KEY (`room_id`) REFERENCES `chat_rooms` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_chat_member_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `chat_room_messages` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `room_id` INT UNSIGNED NOT NULL,
  `sender_id` INT UNSIGNED NOT NULL,
  `body` VARCHAR(2000) NOT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_chat_room_messages` (`room_id`, `id`),
  CONSTRAINT `fk_chat_room_message_room` FOREIGN KEY (`room_id`) REFERENCES `chat_rooms` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_chat_room_message_sender` FOREIGN KEY (`sender_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 1) Pindahkan percakapan 1:1 lama (siswa <-> admin) menjadi ruang pribadi.
INSERT IGNORE INTO `chat_rooms` (`school_id`, `room_key`, `kind`, `last_message_at`)
SELECT t.school_id,
       CONCAT('dm:', LEAST(t.student_id, t.admin_id), ':', GREATEST(t.student_id, t.admin_id)),
       'direct',
       t.last_message_at
FROM `school_chat_threads` t;

-- 2) Daftarkan kedua pihak sebagai anggota ruang tersebut.
INSERT IGNORE INTO `chat_room_members` (`room_id`, `user_id`)
SELECT r.id, t.student_id
FROM `chat_rooms` r
JOIN `school_chat_threads` t ON t.school_id = r.school_id
  AND r.room_key = CONCAT('dm:', LEAST(t.student_id, t.admin_id), ':', GREATEST(t.student_id, t.admin_id))
UNION
SELECT r.id, t.admin_id
FROM `chat_rooms` r
JOIN `school_chat_threads` t ON t.school_id = r.school_id
  AND r.room_key = CONCAT('dm:', LEAST(t.student_id, t.admin_id), ':', GREATEST(t.student_id, t.admin_id));

-- 3) Salin isi pesan lama, hanya jika tabel pesan baru masih kosong.
INSERT INTO `chat_room_messages` (`room_id`, `sender_id`, `body`, `created_at`)
SELECT r.id, m.sender_id, m.message, m.created_at
FROM `school_chat_messages` m
JOIN `school_chat_threads` t ON t.id = m.thread_id
JOIN `chat_rooms` r ON r.school_id = t.school_id
  AND r.room_key = CONCAT('dm:', LEAST(t.student_id, t.admin_id), ':', GREATEST(t.student_id, t.admin_id))
WHERE NOT EXISTS (SELECT 1 FROM `chat_room_messages`)
ORDER BY m.created_at, m.id;

-- 4) Riwayat lama ditandai sudah dibaca, supaya tidak muncul sebagai pesan baru semua.
UPDATE `chat_room_members` mb
SET mb.last_read_id = (SELECT COALESCE(MAX(x.id), 0) FROM `chat_room_messages` x WHERE x.room_id = mb.room_id)
WHERE mb.last_read_id = 0
  AND mb.room_id IN (SELECT id FROM `chat_rooms` WHERE kind = 'direct');

-- 5) Batas "hapus riwayat" lama dipetakan ke ID pesan.
UPDATE `chat_room_members` mb
JOIN `chat_rooms` r ON r.id = mb.room_id
JOIN `school_chat_threads` t ON t.school_id = r.school_id
  AND r.room_key = CONCAT('dm:', LEAST(t.student_id, t.admin_id), ':', GREATEST(t.student_id, t.admin_id))
JOIN `school_chat_clear_state` c ON c.thread_id = t.id AND c.user_id = mb.user_id
SET mb.cleared_before_id = (
  SELECT COALESCE(MAX(x.id), 0) FROM `chat_room_messages` x
  WHERE x.room_id = mb.room_id AND x.created_at <= c.cleared_at
);
