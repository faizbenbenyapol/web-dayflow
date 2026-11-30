-- =====================================================
-- Migration: ถอด Google Drive ออก — ไฟล์ทุกไฟล์อยู่บนเซิร์ฟเวอร์เท่านั้น
--
-- 1. ลบแถวไฟล์ที่อยู่แต่ใน Drive (drive_id มีค่า แต่ไม่มี file_path) ก่อนทิ้งคอลัมน์
--    คำสั่งลบต้องรันเฉพาะตอนคอลัมน์ยังอยู่ จึงใช้ prepared statement ที่มี guard จาก
--    information_schema แบบเดียวกับ 035 (ตอนรันซ้ำหลังคอลัมน์ถูกทิ้งแล้วจะข้าม)
--    โฟลเดอร์ที่เคยมีแต่ใน Drive ไม่มี file_path อยู่แล้ว จึงเก็บแถวไว้ตามเดิม
-- 2. ทิ้ง index idx_user_drive ก่อน (ถ้ามี) แล้วทิ้งคอลัมน์ drive_id
-- 3. ทิ้งตาราง drive_links (สคีมาไม่มีตารางอื่นที่ชื่อมีคำว่า drive)
-- รันซ้ำได้: ทุกคำสั่งมี guard หรือ IF EXISTS
-- =====================================================

SET NAMES utf8mb4;

-- 1. แถวไฟล์ที่อยู่แต่ใน Drive: drive_id มีค่า แต่ไม่มีไฟล์บนเซิร์ฟเวอร์
SET @has_drive_id := (
    SELECT COUNT(*) FROM information_schema.columns
    WHERE table_schema = DATABASE() AND table_name = 'files' AND column_name = 'drive_id'
);
SET @delete_drive_rows := IF(@has_drive_id > 0,
    'DELETE FROM `files` WHERE `drive_id` IS NOT NULL AND `file_path` IS NULL AND `type` = ''file''',
    'SELECT 1');
PREPARE delete_drive_rows FROM @delete_drive_rows;
EXECUTE delete_drive_rows;
DEALLOCATE PREPARE delete_drive_rows;

-- 2. index ที่ 035 สร้างไว้ (user_id, drive_id) ต้องทิ้งก่อนคอลัมน์
SET @has_drive_index := (
    SELECT COUNT(*) FROM information_schema.statistics
    WHERE table_schema = DATABASE() AND table_name = 'files' AND index_name = 'idx_user_drive'
);
SET @drop_drive_index := IF(@has_drive_index > 0, 'ALTER TABLE `files` DROP INDEX `idx_user_drive`', 'SELECT 1');
PREPARE drop_drive_index FROM @drop_drive_index;
EXECUTE drop_drive_index;
DEALLOCATE PREPARE drop_drive_index;

-- 3. คอลัมน์และตารางที่เหลือ
ALTER TABLE `files` DROP COLUMN IF EXISTS `drive_id`;
DROP TABLE IF EXISTS `drive_links`;
