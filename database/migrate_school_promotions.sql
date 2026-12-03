SET @migration_sql = IF(
  (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='users' AND column_name='school_student_status') = 0,
  "ALTER TABLE `users` ADD COLUMN `school_student_status` ENUM('enrolled','graduated') NOT NULL DEFAULT 'enrolled' AFTER `grade_level`",
  'SELECT 1'
);
PREPARE migration_stmt FROM @migration_sql;
EXECUTE migration_stmt;
DEALLOCATE PREPARE migration_stmt;

CREATE TABLE IF NOT EXISTS `school_grade_promotions` (
  `id`                  INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `school_id`           INT UNSIGNED NOT NULL,
  `academic_year`       CHAR(9) NOT NULL,
  `promoted_by`         INT UNSIGNED NULL,
  `x_promoted_count`    INT UNSIGNED NOT NULL DEFAULT 0,
  `xi_promoted_count`   INT UNSIGNED NOT NULL DEFAULT 0,
  `xii_graduated_count` INT UNSIGNED NOT NULL DEFAULT 0,
  `created_at`          TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_school_grade_promotions_year` (`school_id`, `academic_year`),
  CONSTRAINT `fk_school_grade_promotions_school` FOREIGN KEY (`school_id`) REFERENCES `schools` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_school_grade_promotions_admin` FOREIGN KEY (`promoted_by`) REFERENCES `users` (`id`)
    ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `school_student_grade_history` (
  `id`            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `school_id`     INT UNSIGNED NOT NULL,
  `user_id`       INT UNSIGNED NOT NULL,
  `class_id`      INT UNSIGNED NULL,
  `grade_level`   ENUM('X','XI','XII') NOT NULL,
  `academic_year` CHAR(9) NOT NULL,
  `recorded_at`   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_school_student_grade_history_year` (`user_id`, `academic_year`),
  KEY `idx_school_student_grade_history_school_year` (`school_id`, `academic_year`),
  CONSTRAINT `fk_school_student_grade_history_school` FOREIGN KEY (`school_id`) REFERENCES `schools` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_school_student_grade_history_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_school_student_grade_history_class` FOREIGN KEY (`class_id`) REFERENCES `school_classes` (`id`)
    ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
