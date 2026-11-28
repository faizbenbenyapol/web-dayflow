-- =====================================================
-- Migration: โครงสร้างโปรเจกต์ชนิดการตลาดและคอนเทนต์ (โปรเจกต์ v2 เฟส P2)
--   - project_channels / project_task_channels: ช่องทางของโปรเจกต์ (เช่น Facebook
--     Instagram) และความเชื่อมโยงช่องทางกับโพสต์ ชื่อช่องทางเทียบแบบ binary
--     เพื่อให้ชื่อที่ต่างวรรณยุกต์ไทยนับเป็นคนละช่องทาง (กฎเดียวกับ component ของ 042)
--   - project_campaigns / project_campaign_results: แคมเปญ (งบ เป้าหมาย ช่วงวัน)
--     และผลลัพธ์ที่กรอกเอง (ยอดเห็น คลิก ลูกค้าเป้าหมาย ยอดขาย)
--   - project_tasks: วันเวลานัดโพสต์ (scheduled_at), สถานะการอนุมัติโพสต์
--     (approval_state + ผู้อนุมัติ เวลา เหตุผลขอแก้) และแคมเปญที่โพสต์ผูกอยู่
--   - seed ช่องทางตั้งต้น 7 ช่องให้โปรเจกต์การตลาดที่มีอยู่แล้ว (เฉพาะตอนสร้างคอลัมน์
--     ครั้งแรก รันซ้ำไม่เพิ่มซ้ำ)
-- ไฟล์นี้รันซ้ำได้: ทุก ALTER ถูกห่อด้วยเงื่อนไข "คอลัมน์ยังไม่มี" และ seed
-- รันเฉพาะรอบที่คอลัมน์ถูกเพิ่มจริง จึงไม่เขียนทับค่าที่ผู้ใช้แก้ภายหลัง
-- =====================================================

SET NAMES utf8mb4;

-- =====================================================
-- 1. ตารางช่องทางและแคมเปญ (ต้องสร้างก่อนเพิ่ม FK ใน project_tasks)
-- =====================================================

-- 1.1 ช่องทางของโปรเจกต์ เรียงด้วย sort (สีจุด/พื้นชิปฝั่งหน้าจอหมุนตามลำดับนี้)
CREATE TABLE IF NOT EXISTS `project_channels` (
  `id`         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `project_id` INT UNSIGNED NOT NULL,
  `name`       VARCHAR(60) NOT NULL,
  `sort`       SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  INDEX `idx_pch_project` (`project_id`, `sort`),
  CONSTRAINT `fk_pch_project` FOREIGN KEY (`project_id`) REFERENCES `projects`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 1.2 ช่องทางของโพสต์หนึ่งโพสต์ (โพสต์เลือกได้หลายช่องทาง)
CREATE TABLE IF NOT EXISTS `project_task_channels` (
  `task_id`    INT UNSIGNED NOT NULL,
  `channel_id` INT UNSIGNED NOT NULL,
  PRIMARY KEY (`task_id`, `channel_id`),
  CONSTRAINT `fk_ptc_task` FOREIGN KEY (`task_id`) REFERENCES `project_tasks`(`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_ptc_channel` FOREIGN KEY (`channel_id`) REFERENCES `project_channels`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 1.3 แคมเปญของโปรเจกต์: งบและเงินที่ใช้จริงเก็บ DECIMAL 2 ตำแหน่ง (กฎหัวข้อ 6 ของสเปก)
--     metric คือผลลัพธ์ที่เลือกใช้เป็น "ตัวหาร" ของต้นทุนต่อผล ค่าว่าง = ยังไม่เลือก
CREATE TABLE IF NOT EXISTS `project_campaigns` (
  `id`         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `project_id` INT UNSIGNED NOT NULL,
  `name`       VARCHAR(120) NOT NULL,
  `goal`       VARCHAR(255) NULL DEFAULT NULL,
  `start_date` DATE NULL DEFAULT NULL,
  `end_date`   DATE NULL DEFAULT NULL,
  `budget`     DECIMAL(12,2) NULL DEFAULT NULL,
  `spent`      DECIMAL(12,2) NULL DEFAULT NULL,
  `metric`     ENUM('seen','clicks','leads','sales') NULL DEFAULT NULL,
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  INDEX `idx_pcamp_project` (`project_id`, `created_at`),
  CONSTRAINT `fk_pcamp_project` FOREIGN KEY (`project_id`) REFERENCES `projects`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 1.4 ผลลัพธ์ที่กรอกเองของแคมเปญ หนึ่งแถวต่อหนึ่งแคมเปญ (ยอดขายเป็นเงิน DECIMAL)
CREATE TABLE IF NOT EXISTS `project_campaign_results` (
  `campaign_id` INT UNSIGNED NOT NULL PRIMARY KEY,
  `seen`        BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `clicks`      BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `leads`       BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `sales`       DECIMAL(12,2) NOT NULL DEFAULT 0,
  CONSTRAINT `fk_pcr_campaign` FOREIGN KEY (`campaign_id`) REFERENCES `project_campaigns`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =====================================================
-- 2. คอลัมน์ใหม่ของ project_tasks (วันนัดโพสต์ การอนุมัติ แคมเปญ)
-- =====================================================

-- 2.0 ธง "ยังไม่มีคอลัมน์ scheduled_at" คำนวณก่อน ALTER (ใช้ทั้งกับ ALTER และ seed)
SET @flag_ptasks := (
    SELECT COUNT(*) FROM information_schema.columns
    WHERE table_schema = DATABASE() AND table_name = 'project_tasks' AND column_name = 'scheduled_at'
);

-- 2.1 เพิ่มคอลัมน์ทั้งหมดครั้งเดียว เฉพาะเมื่อยังไม่มี scheduled_at
--     - scheduled_at: วันเวลานัดโพสต์ (NULL = ยังไม่ลงวัน EDGE-M1)
--     - approval_state: none/pending/approved/changes_requested ผูกกับผู้อนุมัติและเหตุผล
--     - campaign_id: แคมเปญที่โพสต์ผูกอยู่ ลบแคมเปญแล้วโพสต์คงอยู่ (SET NULL)
SET @ddl_ptasks := IF(@flag_ptasks = 0,
    'ALTER TABLE `project_tasks`
       ADD COLUMN `scheduled_at` DATETIME NULL DEFAULT NULL,
       ADD COLUMN `approval_state` ENUM(''none'',''pending'',''approved'',''changes_requested'') NOT NULL DEFAULT ''none'',
       ADD COLUMN `approval_by` INT UNSIGNED NULL DEFAULT NULL,
       ADD COLUMN `approval_at` TIMESTAMP NULL DEFAULT NULL,
       ADD COLUMN `approval_note` TEXT NULL,
       ADD COLUMN `campaign_id` INT UNSIGNED NULL DEFAULT NULL,
       ADD INDEX `idx_ptasks_scheduled` (`project_id`, `scheduled_at`),
       ADD INDEX `idx_ptasks_campaign` (`campaign_id`),
       ADD CONSTRAINT `fk_ptasks_campaign` FOREIGN KEY (`campaign_id`) REFERENCES `project_campaigns`(`id`) ON DELETE SET NULL',
    'SELECT 1'
);

PREPARE s FROM @ddl_ptasks;
EXECUTE s;
DEALLOCATE PREPARE s;

-- 2.2 approval_by ต้องมี index ก่อนใส่ FK ถ้ายังไม่มี (แยกขั้นเพราะ FK บนคอลัมน์เดียวกับ ALTER ข้างบน)
SET @flag_appr_by := (
    SELECT COUNT(*) FROM information_schema.statistics
    WHERE table_schema = DATABASE() AND table_name = 'project_tasks' AND index_name = 'idx_ptasks_appr_by'
);
SET @ddl_appr_by := IF(@flag_appr_by = 0,
    'ALTER TABLE `project_tasks` ADD INDEX `idx_ptasks_appr_by` (`approval_by`)',
    'SELECT 1'
);
PREPARE s FROM @ddl_appr_by;
EXECUTE s;
DEALLOCATE PREPARE s;

SET @flag_appr_fk := (
    SELECT COUNT(*) FROM information_schema.table_constraints
    WHERE table_schema = DATABASE() AND table_name = 'project_tasks'
      AND constraint_name = 'fk_ptasks_appr_by' AND constraint_type = 'FOREIGN KEY'
);
SET @ddl_appr_fk := IF(@flag_appr_fk = 0,
    'ALTER TABLE `project_tasks` ADD CONSTRAINT `fk_ptasks_appr_by` FOREIGN KEY (`approval_by`) REFERENCES `users`(`id`) ON DELETE SET NULL',
    'SELECT 1'
);
PREPARE s FROM @ddl_appr_fk;
EXECUTE s;
DEALLOCATE PREPARE s;

-- =====================================================
-- 3. seed ช่องทางตั้งต้น 7 ช่องให้โปรเจกต์การตลาดทุกโปรเจกต์ที่ยังไม่มีช่องทาง
--    รันเฉพาะรอบที่เพิ่มคอลัมน์ scheduled_at จริง (รอบสองไม่เพิ่มซ้ำ)
--    เรียงตามลำดับที่ mockup แสดง Facebook Instagram TikTok LINE OA YouTube เว็บไซต์ อีเมล
-- =====================================================

SET @seed_channels := IF(@flag_ptasks = 0,
    'INSERT INTO `project_channels` (`project_id`, `name`, `sort`)
     SELECT p.id, c.name, c.sort
     FROM `projects` p
     JOIN (SELECT ''Facebook'' AS name, 0 AS sort
           UNION ALL SELECT ''Instagram'', 1
           UNION ALL SELECT ''TikTok'', 2
           UNION ALL SELECT ''LINE OA'', 3
           UNION ALL SELECT ''YouTube'', 4
           UNION ALL SELECT ''เว็บไซต์'', 5
           UNION ALL SELECT ''อีเมล'', 6) c
     WHERE p.type = ''marketing''
       AND NOT EXISTS (SELECT 1 FROM `project_channels` x WHERE x.project_id = p.id)',
    'SELECT 1'
);
PREPARE s FROM @seed_channels;
EXECUTE s;
DEALLOCATE PREPARE s;
