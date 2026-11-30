-- =====================================================
-- Migration: แยกที่มาของไฟล์ — นับโควตาเฉพาะไฟล์ที่อัปจากเมนูไฟล์
--
-- files.origin = 'menu' (อัปจากหน้าเมนูไฟล์) หรือ 'project' (ไฟล์แนบงาน,
-- ใบเสร็จ, โลโก้ผู้ออกเอกสาร ซึ่งเก็บในโฟลเดอร์ของเมนูไฟล์เหมือนกันแต่ไม่นับโควตา)
--
-- เพิ่มคอลัมน์เฉพาะตอนยังไม่มี และ backfill ใต้เงื่อนไขเดียวกัน (รันซ้ำแล้ว
-- ต้องไม่เขียนทับ origin ที่ผู้ใช้/ระบบตั้งไว้แล้ว) ใช้ prepared statement
-- ที่ guard ด้วย information_schema แบบเดียวกับ 035/047
-- files ไม่มี updated_at ON UPDATE จึงไม่ต้องคงค่าเวลาแก้ไข
-- =====================================================

SET NAMES utf8mb4;

SET @has_origin := (
    SELECT COUNT(*) FROM information_schema.columns
    WHERE table_schema = DATABASE() AND table_name = 'files' AND column_name = 'origin'
);

SET @ddl := IF(@has_origin = 0,
    'ALTER TABLE `files` ADD COLUMN `origin` ENUM(''menu'',''project'') NOT NULL DEFAULT ''menu'' AFTER `type`',
    'SELECT 1');
PREPARE add_origin FROM @ddl;
EXECUTE add_origin;
DEALLOCATE PREPARE add_origin;

-- 1. ไฟล์ที่อ้างจากใบเสร็จของค่าใช้จ่าย
SET @backfill_receipts := IF(@has_origin = 0,
    'UPDATE `files` f JOIN `project_expense_receipts` r ON r.file_id = f.id
     SET f.origin = ''project'' WHERE f.origin = ''menu''',
    'SELECT 1');
PREPARE backfill_receipts FROM @backfill_receipts;
EXECUTE backfill_receipts;
DEALLOCATE PREPARE backfill_receipts;

-- 2. ไฟล์โลโก้ผู้ออกเอกสารของโปรเจกต์
SET @backfill_logos := IF(@has_origin = 0,
    'UPDATE `files` f JOIN `projects` p ON p.issuer_logo_file_id = f.id
     SET f.origin = ''project'' WHERE f.origin = ''menu''',
    'SELECT 1');
PREPARE backfill_logos FROM @backfill_logos;
EXECUTE backfill_logos;
DEALLOCATE PREPARE backfill_logos;

-- 3. ไฟล์ที่ผูกกับงานและอยู่ในโฟลเดอร์ "ไฟล์แนบ · <โปรเจกต์>"
--    ไฟล์ที่ผู้ใช้เลือกจากเมนูไฟล์มาแนบงาน (อยู่ที่อื่น) ยังเป็น 'menu'
--    เทียบชื่อโฟลเดอร์ภาษาไทยด้วย utf8mb4_bin ตามกฎของโปรเจกต์
SET @backfill_attachments := IF(@has_origin = 0,
    'UPDATE `files` f
     JOIN `project_task_files` a ON a.file_id = f.id
     JOIN `files` p ON p.id = f.parent_id
     SET f.origin = ''project''
     WHERE f.origin = ''menu'' AND p.name COLLATE utf8mb4_bin LIKE ''ไฟล์แนบ · %''',
    'SELECT 1');
PREPARE backfill_attachments FROM @backfill_attachments;
EXECUTE backfill_attachments;
DEALLOCATE PREPARE backfill_attachments;
