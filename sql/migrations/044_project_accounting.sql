-- =====================================================
-- Migration: โครงสร้างโปรเจกต์บัญชีและการเงิน (โปรเจกต์ v2 เฟส P3)
--   - project_budget_categories: งบประมาณต่อหมวด (REQ-F1)
--   - project_expenses + project_expense_receipts: ค่าใช้จ่ายพร้อมขั้นอนุมัติ
--     (REQ-F2) และใบเสร็จแนบ (REQ-F3 — ไฟล์เก็บในคลังของผู้แนบตามแบบไฟล์แนบงาน)
--   - project_contacts: สมุดรายชื่อลูกค้า/ผู้ขาย (REQ-F4) ข้อมูลส่วนบุคคล
--     เห็นเฉพาะคนในโปรเจกต์ ไม่ออกทางลิงก์แชร์
--   - project_documents + project_document_items + project_document_payments:
--     ใบเสนอราคา/ใบแจ้งหนี้ (REQ-F6) เลขเอกสารรันต่อโปรเจกต์-ชนิด-ปี พ.ศ.
--     (REQ-F7) การแปลงใบเสนอราคา (REQ-F8) และการรับเงินหลายครั้ง (REQ-F9)
--   - projects: ข้อมูลผู้ออกเอกสารต่อโปรเจกต์ (REQ-F5) และสวิตช์
--     share_show_money สำหรับลิงก์แชร์ของโปรเจกต์บัญชี (REQ-P11: ค่าเริ่มต้น
--     แขกไม่เห็นจำนวนเงิน เจ้าของเลือก "แชร์ตัวเลขเงินด้วย" แล้วจึงเห็น)
-- ไฟล์นี้รันซ้ำได้: ทุก ALTER ถูกห่อด้วยเงื่อนไข "คอลัมน์ยังไม่มี"
-- =====================================================

SET NAMES utf8mb4;

-- =====================================================
-- 1. ตารางใหม่ทั้งหมด (สร้างก่อนเพิ่ม FK ข้าม)
-- =====================================================

-- 1.1 หมวดงบประมาณของโปรเจกต์ งบเป็นเงิน DECIMAL(12,2) ค่าว่าง = ยังไม่ตั้งงบ
CREATE TABLE IF NOT EXISTS `project_budget_categories` (
  `id`         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `project_id` INT UNSIGNED NOT NULL,
  `name`       VARCHAR(60) NOT NULL,
  `budget`     DECIMAL(12,2) NULL DEFAULT NULL,
  `sort`       SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  INDEX `idx_pbc_project` (`project_id`, `sort`),
  CONSTRAINT `fk_pbc_project` FOREIGN KEY (`project_id`) REFERENCES `projects`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 1.2 สมุดรายชื่อลูกค้า/ผู้ขาย: ข้อมูลที่ใช้ออกเอกสาร เห็นเฉพาะคนในโปรเจกต์
CREATE TABLE IF NOT EXISTS `project_contacts` (
  `id`           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `project_id`   INT UNSIGNED NOT NULL,
  `name`         VARCHAR(120) NOT NULL,
  `address`      VARCHAR(255) NULL DEFAULT NULL,
  `tax_id`       VARCHAR(20) NULL DEFAULT NULL,
  `branch`       VARCHAR(60) NULL DEFAULT NULL,
  `contact_name` VARCHAR(120) NULL DEFAULT NULL,
  `phone`        VARCHAR(40) NULL DEFAULT NULL,
  `created_at`   TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  INDEX `idx_pcon_project` (`project_id`, `name`),
  CONSTRAINT `fk_pcon_project` FOREIGN KEY (`project_id`) REFERENCES `projects`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 1.3 ค่าใช้จ่ายของโปรเจกต์ ขั้น: draft → pending → approved/rejected → paid
--     (REQ-F2) "ใช้จริง" ของงบนับเฉพาะ state approved และ paid
CREATE TABLE IF NOT EXISTS `project_expenses` (
  `id`          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `project_id`  INT UNSIGNED NOT NULL,
  `title`       VARCHAR(255) NOT NULL,
  `amount`      DECIMAL(12,2) NOT NULL DEFAULT 0,
  `category_id` INT UNSIGNED NULL DEFAULT NULL,
  `vendor_id`   INT UNSIGNED NULL DEFAULT NULL,
  `expense_date` DATE NULL DEFAULT NULL,
  `state`       ENUM('draft','pending','approved','rejected','paid') NOT NULL DEFAULT 'draft',
  `note`        VARCHAR(500) NULL DEFAULT NULL,
  `created_by`  INT UNSIGNED NULL DEFAULT NULL,
  `approval_by` INT UNSIGNED NULL DEFAULT NULL,
  `approval_at` TIMESTAMP NULL DEFAULT NULL,
  `paid_by`     INT UNSIGNED NULL DEFAULT NULL,
  `paid_at`     TIMESTAMP NULL DEFAULT NULL,
  `created_at`  TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  `updated_at`  TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX `idx_pexp_project` (`project_id`, `state`),
  CONSTRAINT `fk_pexp_project`  FOREIGN KEY (`project_id`)  REFERENCES `projects`(`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_pexp_category` FOREIGN KEY (`category_id`) REFERENCES `project_budget_categories`(`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_pexp_created`  FOREIGN KEY (`created_by`)  REFERENCES `users`(`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_pexp_approver` FOREIGN KEY (`approval_by`) REFERENCES `users`(`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_pexp_payer`    FOREIGN KEY (`paid_by`)     REFERENCES `users`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 1.4 ใบเสร็จของค่าใช้จ่าย: ไฟล์อยู่ในคลังของผู้แนบ (file_id) ตามแบบไฟล์แนบงาน
CREATE TABLE IF NOT EXISTS `project_expense_receipts` (
  `expense_id` INT UNSIGNED NOT NULL,
  `file_id`    INT UNSIGNED NOT NULL,
  `added_by`   INT UNSIGNED NULL DEFAULT NULL,
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`expense_id`, `file_id`),
  CONSTRAINT `fk_perr_expense` FOREIGN KEY (`expense_id`) REFERENCES `project_expenses`(`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_perr_file`    FOREIGN KEY (`file_id`)    REFERENCES `files`(`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_perr_adder`   FOREIGN KEY (`added_by`)   REFERENCES `users`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 1.5 ใบเสนอราคา/ใบแจ้งหนี้ เลขเอกสาร QT-2569-0001 / INV-2569-0001
--     doc_year/doc_seq เก็บไว้รันเลขต่อปีพ.ศ. (EDGE-F4) doc_number NULL = ยังเป็นร่าง
--     state เก็บ draft/issued/sent/cancelled ส่วน ชำระบางส่วน/ชำระแล้ว/เกินกำหนด
--     คำนวณจากการรับเงินและวันครบกำหนดตอนส่ง payload (REQ-F9)
CREATE TABLE IF NOT EXISTS `project_documents` (
  `id`            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `project_id`    INT UNSIGNED NOT NULL,
  `doc_type`      ENUM('quotation','invoice') NOT NULL,
  `doc_year`      SMALLINT UNSIGNED NULL DEFAULT NULL,
  `doc_seq`       INT UNSIGNED NULL DEFAULT NULL,
  `doc_number`    VARCHAR(20) NULL DEFAULT NULL,
  `state`         ENUM('draft','issued','sent','cancelled') NOT NULL DEFAULT 'draft',
  `contact_id`    INT UNSIGNED NULL DEFAULT NULL,
  `issue_date`    DATE NULL DEFAULT NULL,
  `due_date`      DATE NULL DEFAULT NULL,
  `vat_mode`      ENUM('none','excluded','included') NOT NULL DEFAULT 'excluded',
  `withholding_rate` ENUM('0','1','2','3','5') NOT NULL DEFAULT '0',
  `note`          VARCHAR(255) NULL DEFAULT NULL,
  `subtotal`      DECIMAL(12,2) NULL DEFAULT NULL,
  `vat`           DECIMAL(12,2) NULL DEFAULT NULL,
  `withholding`   DECIMAL(12,2) NULL DEFAULT NULL,
  `net_total`     DECIMAL(12,2) NULL DEFAULT NULL,
  `quotation_id`  INT UNSIGNED NULL DEFAULT NULL,
  `created_by`    INT UNSIGNED NULL DEFAULT NULL,
  `issued_by`     INT UNSIGNED NULL DEFAULT NULL,
  `issued_at`     TIMESTAMP NULL DEFAULT NULL,
  `cancelled_by`  INT UNSIGNED NULL DEFAULT NULL,
  `cancelled_at`  TIMESTAMP NULL DEFAULT NULL,
  `created_at`    TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  `updated_at`    TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY `uq_pdoc_number` (`project_id`, `doc_number`),
  INDEX `idx_pdoc_list` (`project_id`, `doc_type`, `created_at`),
  INDEX `idx_pdoc_year` (`project_id`, `doc_type`, `doc_year`, `doc_seq`),
  CONSTRAINT `fk_pdoc_project`   FOREIGN KEY (`project_id`)   REFERENCES `projects`(`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_pdoc_contact`   FOREIGN KEY (`contact_id`)   REFERENCES `project_contacts`(`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_pdoc_quotation` FOREIGN KEY (`quotation_id`) REFERENCES `project_documents`(`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_pdoc_creator`   FOREIGN KEY (`created_by`)   REFERENCES `users`(`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_pdoc_issuer`    FOREIGN KEY (`issued_by`)    REFERENCES `users`(`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_pdoc_canceler`  FOREIGN KEY (`cancelled_by`) REFERENCES `users`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 1.6 รายการสินค้า/บริการของเอกสาร line_total ปัดครึ่งขึ้นที่ระดับบรรทัด (หัวข้อ 6)
CREATE TABLE IF NOT EXISTS `project_document_items` (
  `id`            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `document_id`   INT UNSIGNED NOT NULL,
  `description`   VARCHAR(255) NOT NULL,
  `quantity`      DECIMAL(10,2) NOT NULL DEFAULT 1,
  `unit_price`    DECIMAL(12,2) NOT NULL DEFAULT 0,
  `line_discount` DECIMAL(12,2) NOT NULL DEFAULT 0,
  `line_total`    DECIMAL(12,2) NOT NULL DEFAULT 0,
  `sort`          SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  INDEX `idx_pdi_doc` (`document_id`, `sort`),
  CONSTRAINT `fk_pdi_doc` FOREIGN KEY (`document_id`) REFERENCES `project_documents`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 1.7 การรับเงินหลายครั้ง (REQ-F9) finance_entry_id ผูกรายการรายรับส่วนตัว
--     ที่สร้างตอนติ๊ก "ลงรายรับรายจ่ายของฉันด้วย" (REQ-F11) ลบการรับเงินแล้ว
--     รายการนั้นถูกลบตามด้วยโค้ด (SET NULL เมื่อ user ลบเอง)
CREATE TABLE IF NOT EXISTS `project_document_payments` (
  `id`               INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `document_id`      INT UNSIGNED NOT NULL,
  `amount`           DECIMAL(12,2) NOT NULL,
  `finance_entry_id` INT UNSIGNED NULL DEFAULT NULL,
  `received_by`      INT UNSIGNED NULL DEFAULT NULL,
  `created_at`       TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  INDEX `idx_pdp_doc` (`document_id`, `created_at`),
  CONSTRAINT `fk_pdp_doc`     FOREIGN KEY (`document_id`)      REFERENCES `project_documents`(`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_pdp_finance` FOREIGN KEY (`finance_entry_id`) REFERENCES `finances`(`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_pdp_user`    FOREIGN KEY (`received_by`)      REFERENCES `users`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =====================================================
-- 2. คอลัมน์ของ projects: ผู้ออกเอกสาร (REQ-F5) + แชร์ตัวเลขเงิน (REQ-P11)
-- =====================================================

SET @flag_projects := (
    SELECT COUNT(*) FROM information_schema.columns
    WHERE table_schema = DATABASE() AND table_name = 'projects' AND column_name = 'issuer_name'
);

SET @ddl_projects := IF(@flag_projects = 0,
    'ALTER TABLE `projects`
       ADD COLUMN `issuer_name`    VARCHAR(120) NULL DEFAULT NULL,
       ADD COLUMN `issuer_address` VARCHAR(255) NULL DEFAULT NULL,
       ADD COLUMN `issuer_tax_id`  VARCHAR(20)  NULL DEFAULT NULL,
       ADD COLUMN `issuer_branch`  VARCHAR(60)  NULL DEFAULT NULL,
       ADD COLUMN `issuer_logo_file_id` INT UNSIGNED NULL DEFAULT NULL,
       ADD COLUMN `share_show_money` TINYINT(1) NOT NULL DEFAULT 0,
       ADD CONSTRAINT `fk_projects_logo` FOREIGN KEY (`issuer_logo_file_id`) REFERENCES `files`(`id`) ON DELETE SET NULL',
    'SELECT 1'
);

PREPARE s FROM @ddl_projects;
EXECUTE s;
DEALLOCATE PREPARE s;
