-- =====================================================
-- Migration: จำอุปกรณ์ 90 วัน + กันคำขอพร้อมกัน (REQ-6, REQ-7, EDGE-9)
--   - remember_tokens.rotated_at: เวลาที่แถวถูกใช้หมุนโทเคนแล้ว
--     แถวที่หมุนแล้วยังใช้ซ้ำได้ภายใน 60 วินาที (consume ตัด expires_at ไว้)
--     แต่ไม่แสดงเป็นอุปกรณ์แยกในรายการ
--   - ADD COLUMN IF NOT EXISTS ทำให้รันซ้ำได้ (scripts/migrate.php --force)
-- =====================================================

SET NAMES utf8mb4;

ALTER TABLE `remember_tokens`
  ADD COLUMN IF NOT EXISTS `rotated_at` DATETIME NULL DEFAULT NULL AFTER `last_used_at`;
