-- =====================================================
-- Migration: แคชข้อมูลข่าว SEC และเศรษฐกิจของหน้าหุ้น
--
-- stock_feed_cache เก็บ payload JSON สั้นๆ ต่อคีย์ เช่น
--   marketaux:news:<user>  ข่าวของหุ้นที่ผู้ใช้ถือ/ติดตาม
--   fred:economy:<user>    ค่าล่าสุดของชุดข้อมูล FRED
--   bot:economy:<user>     อัตราแลกเปลี่ยน USD/THB จาก BOT
--   sec:company_tickers    แผนที่ ticker → CIK (ใช้ร่วมกันทุกบัญชี)
--   sec:filings:<user>:<ticker>  เอกสารล่าสุดของหุ้นตัวหนึ่ง
--
-- cache_key จึงเป็นข้อความสั้นที่ระบุที่มาและเจ้าของข้อมูล ไม่มี foreign key
-- เพราะบางรายการ (แผนที่ CIK ของ SEC) ไม่ได้เป็นข้อมูลของผู้ใช้คนใดคนหนึ่ง
-- รันซ้ำได้: ใช้ CREATE TABLE IF NOT EXISTS
-- =====================================================

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS `stock_feed_cache` (
  `cache_key`  VARCHAR(191) NOT NULL,
  `payload`    MEDIUMTEXT NOT NULL,
  `fetched_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`cache_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
