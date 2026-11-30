-- =====================================================
-- Migration: ตู้เซฟ (safe) — เก็บความลับรายบัญชี
--
-- safe_settings: การตั้งค่าตู้เซฟของแต่ละบัญชี (คำถามกู้คืน, คำใบ้, เกลือ/กุญแจ
--   ที่ห่อหุ้มด้วย PIN และคำตอบ) ดัชนีหลักคือ user_id หนึ่งแถวต่อบัญชี
-- safe_items: รายการในตู้เซฟ ชื่อและชนิดเป็นข้อความธรรมดาเพื่อค้นหาได้
--   ส่วน username/secret/url/note ถูกเข้ารหัสอยู่ใน payload
--
-- กุญแจข้อมูล (DK) ไม่เคยเก็บแบบธรรมดา: เก็บเฉพาะ pin_wrap / answer_wrap
--   ที่ผนึกด้วย KEK ซึ่งderive จาก PIN / คำตอบ + เกลือ + APP_KEY ของเซิร์ฟเวอร์
--   ฐานข้อมูลที่ถูกขโมยไปจึงเดา PIN หกหลักไม่ได้ด้วยตัวเอง
--
-- รันซ้ำได้: ใช้ CREATE TABLE IF NOT EXISTS ทั้งสองตาราง
-- =====================================================

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS `safe_settings` (
  `user_id`            INT UNSIGNED NOT NULL,
  `question`           VARCHAR(255) NOT NULL,
  `hint`               VARCHAR(255) NULL,
  `pin_salt`           VARBINARY(16) NOT NULL,
  `pin_wrap`           VARBINARY(128) NOT NULL,
  `answer_salt`        VARBINARY(16) NOT NULL,
  `answer_wrap`        VARBINARY(128) NOT NULL,
  `failed_pin`         TINYINT UNSIGNED NOT NULL DEFAULT 0,
  `pin_locked_until`   DATETIME NULL,
  `failed_answer`      TINYINT UNSIGNED NOT NULL DEFAULT 0,
  `answer_locked_until` DATETIME NULL,
  `created_at`         TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`         TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`user_id`),
  CONSTRAINT `fk_safe_settings_user` FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `safe_items` (
  `id`         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`    INT UNSIGNED NOT NULL,
  `name`       VARCHAR(120) NOT NULL,
  `kind`       ENUM('password','api_key','other') NOT NULL DEFAULT 'password',
  `payload`    MEDIUMBLOB NOT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  INDEX `idx_safe_items_user` (`user_id`),
  CONSTRAINT `fk_safe_items_user` FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
