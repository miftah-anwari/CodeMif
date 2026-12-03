-- Buka kunci modul per sekolah: siswa di sekolah ini dapat memilih kursus yang sebelumnya terkunci prasyarat.
-- Jalankan pada database yang sudah dipilih. Aman dijalankan ulang (IF NOT EXISTS).

CREATE TABLE IF NOT EXISTS `school_course_unlocks` (
  `school_id` INT UNSIGNED NOT NULL,
  `course_id` INT UNSIGNED NOT NULL,
  `unlocked_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`school_id`, `course_id`),
  KEY `idx_school_course_unlocks_course` (`course_id`),
  CONSTRAINT `fk_school_course_unlocks_school` FOREIGN KEY (`school_id`) REFERENCES `schools` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_school_course_unlocks_course` FOREIGN KEY (`course_id`) REFERENCES `courses` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
