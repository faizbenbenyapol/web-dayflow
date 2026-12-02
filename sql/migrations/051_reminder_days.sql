-- =====================================================
-- Migration: วันที่แจ้งเตือนล่วงหน้าต่อรายการ (แพลนเนอร์ + รายจ่ายประจำ)
--
-- calendar_events.remind_days        CSV ของวันล่วงหน้าที่ผู้ใช้ติ๊ก เช่น "0,1,7"
--                                    ค่าว่าง = ไม่แจ้งเตือน (รายการเดิมจึงเงียบไว้ก่อน)
-- subscriptions.remind_days          เช่นเดียวกัน ใช้แทน alert_days ในรอบถัดไป
--                                    ของเดิมแปลงจาก alert_days เป็นค่าเดียวที่ไม่เกินค่าเดิม
-- user_settings.event_remind_default ค่าเริ่มของกิจกรรมใหม่ (slice 3 ใช้)
-- user_settings.subscription_remind_default
--                                    ค่าเริ่มของรายจ่ายประจำใหม่ (slice 3 ใช้)
--
-- รันซ้ำได้: เพิ่มคอลัมน์และ backfill อยู่ใต้เงื่อนไข information_schema
-- รอบที่สองจึงทำ SELECT 1 และไม่เขียนทับวันที่ผู้ใช้ตั้งไว้แล้ว
-- =====================================================

SET NAMES utf8mb4;

-- 1. วันแจ้งเตือนของกิจกรรมในแพลนเนอร์
SET @has_event_remind_days := (
    SELECT COUNT(*)
    FROM information_schema.columns
    WHERE table_schema = DATABASE()
      AND table_name = 'calendar_events'
      AND column_name = 'remind_days'
);
SET @event_remind_days_sql := IF(
    @has_event_remind_days = 0,
    'ALTER TABLE calendar_events ADD COLUMN remind_days VARCHAR(16) NOT NULL DEFAULT ''''',
    'SELECT 1'
);
PREPARE event_remind_days_stmt FROM @event_remind_days_sql;
EXECUTE event_remind_days_stmt;
DEALLOCATE PREPARE event_remind_days_stmt;

-- 2. วันแจ้งเตือนของรายจ่ายประจำ พร้อมแปลงค่า alert_days เดิม
--    เลือกค่ามากที่สุดใน {0,1,3,7} ที่ไม่เกิน alert_days (14→7, 5→3, 3→3, 2→1, 0→0)
SET @has_sub_remind_days := (
    SELECT COUNT(*)
    FROM information_schema.columns
    WHERE table_schema = DATABASE()
      AND table_name = 'subscriptions'
      AND column_name = 'remind_days'
);
SET @has_sub_updated_at := (
    SELECT COUNT(*)
    FROM information_schema.columns
    WHERE table_schema = DATABASE()
      AND table_name = 'subscriptions'
      AND column_name = 'updated_at'
);
SET @sub_remind_days_sql := IF(
    @has_sub_remind_days = 0,
    'ALTER TABLE subscriptions ADD COLUMN remind_days VARCHAR(16) NOT NULL DEFAULT ''''',
    'SELECT 1'
);
PREPARE sub_remind_days_stmt FROM @sub_remind_days_sql;
EXECUTE sub_remind_days_stmt;
DEALLOCATE PREPARE sub_remind_days_stmt;

-- backfill ใช้เงื่อนไขเดียวกับการเพิ่มคอลัมน์ รอบที่สองจึงไม่แตะข้อมูลจริง
SET @sub_remind_backfill_sql := IF(
    @has_sub_remind_days = 0,
    IF(
        @has_sub_updated_at = 1,
        'UPDATE subscriptions SET remind_days = CASE WHEN alert_days >= 7 THEN ''7'' WHEN alert_days >= 3 THEN ''3'' WHEN alert_days >= 1 THEN ''1'' ELSE ''0'' END, updated_at = updated_at',
        'UPDATE subscriptions SET remind_days = CASE WHEN alert_days >= 7 THEN ''7'' WHEN alert_days >= 3 THEN ''3'' WHEN alert_days >= 1 THEN ''1'' ELSE ''0'' END'
    ),
    'SELECT 1'
);
PREPARE sub_remind_backfill_stmt FROM @sub_remind_backfill_sql;
EXECUTE sub_remind_backfill_stmt;
DEALLOCATE PREPARE sub_remind_backfill_stmt;

-- 3. ค่าเริ่มต้นของวันแจ้งเตือนในหน้าตั้งค่า (ยังไม่ใช้จนถึง slice 3)
SET @has_event_remind_default := (
    SELECT COUNT(*)
    FROM information_schema.columns
    WHERE table_schema = DATABASE()
      AND table_name = 'user_settings'
      AND column_name = 'event_remind_default'
);
SET @event_remind_default_sql := IF(
    @has_event_remind_default = 0,
    'ALTER TABLE user_settings ADD COLUMN event_remind_default VARCHAR(16) NOT NULL DEFAULT ''0,1''',
    'SELECT 1'
);
PREPARE event_remind_default_stmt FROM @event_remind_default_sql;
EXECUTE event_remind_default_stmt;
DEALLOCATE PREPARE event_remind_default_stmt;

SET @has_subscription_remind_default := (
    SELECT COUNT(*)
    FROM information_schema.columns
    WHERE table_schema = DATABASE()
      AND table_name = 'user_settings'
      AND column_name = 'subscription_remind_default'
);
SET @subscription_remind_default_sql := IF(
    @has_subscription_remind_default = 0,
    'ALTER TABLE user_settings ADD COLUMN subscription_remind_default VARCHAR(16) NOT NULL DEFAULT ''1,3''',
    'SELECT 1'
);
PREPARE subscription_remind_default_stmt FROM @subscription_remind_default_sql;
EXECUTE subscription_remind_default_stmt;
DEALLOCATE PREPARE subscription_remind_default_stmt;
