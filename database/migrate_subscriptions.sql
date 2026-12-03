-- Langganan platform per sekolah: masa coba, paket, dan pengaturan harga.
-- Jalankan pada database yang sudah dipilih. Aman dijalankan ulang (IF NOT EXISTS / INSERT IGNORE).

CREATE TABLE IF NOT EXISTS `app_settings` (
  `setting_key` VARCHAR(60) NOT NULL,
  `setting_value` VARCHAR(255) NOT NULL,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`setting_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `school_subscriptions` (
  `school_id` INT UNSIGNED NOT NULL,
  `plan` VARCHAR(20) NULL,
  `ends_at` DATETIME NOT NULL,
  `last_due_notice_on` DATE NULL,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`school_id`),
  CONSTRAINT `fk_school_subscriptions_school` FOREIGN KEY (`school_id`) REFERENCES `schools` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `subscription_logs` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `school_id` INT UNSIGNED NOT NULL,
  `action` VARCHAR(40) NOT NULL,
  `detail` VARCHAR(255) NULL,
  `actor_id` INT UNSIGNED NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_subscription_logs_school` (`school_id`, `created_at`),
  CONSTRAINT `fk_subscription_logs_school` FOREIGN KEY (`school_id`) REFERENCES `schools` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `app_settings` (`setting_key`, `setting_value`) VALUES
  ('trial_days', '14'),
  ('price_monthly', '20000'),
  ('price_semester', '100000'),
  ('price_yearly', '195000');

-- Bukti pembayaran dari admin sekolah (diperiksa super admin).
CREATE TABLE IF NOT EXISTS `subscription_payments` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `school_id` INT UNSIGNED NOT NULL,
  `submitted_by` INT UNSIGNED NULL,
  `plan` VARCHAR(20) NOT NULL,
  `message` VARCHAR(500) NULL,
  `proof_path` VARCHAR(255) NOT NULL,
  `status` ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
  `review_note` VARCHAR(255) NULL,
  `reviewed_by` INT UNSIGNED NULL,
  `reviewed_at` DATETIME NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_subscription_payments_status` (`status`, `created_at`),
  KEY `idx_subscription_payments_school` (`school_id`, `created_at`),
  CONSTRAINT `fk_subscription_payments_school` FOREIGN KEY (`school_id`) REFERENCES `schools` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
