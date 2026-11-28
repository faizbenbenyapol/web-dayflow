-- =====================================================
-- Migration: โน้ต v2 — ตารางการโยง และย้ายข้อมูล "จดด่วน" เดิม
--   - note_links: โยงโน้ต↔โน้ต (REQ-N4) ลบโน้ตฝั่งไหนก็หายตาม CASCADE (EDGE-N5)
--   - note_task_links: โยงโน้ต↔งาน (REQ-N6) ลบฝั่งไหนก็หายตาม CASCADE (EDGE-N8)
--   - ย้ายข้อมูล quick_items เป็นโน้ตจริง (REQ-N2): โน้ตเดียวต่อบัญชีชื่อ "จดด่วนเดิม"
--     แท็ก "จดด่วน" และบล็อกเช็กลิสต์หนึ่งบล็อก ข้อเรียงตามเวลาที่จด สถานะติ๊กคงเดิม
--     (เช็กลิสต์เก็บ JSON [{"text": "...", "checked": true}] รูปแบบเดียวกับ notes.js)
--   - ไม่ลบ/ไม่แตะแถวของ quick_items (คงไว้เป็นแหล่งอ้างอิงเดิม หน้าเก่าจะถูกถอด
--     ใน slice ถัดไปพร้อมกับที่ทางเข้าจดด่วนใหม่พร้อมใช้)
--   - การย้ายรันซ้ำได้: สร้างโน้ตเฉพาะบัญชีที่ยังไม่มีโน้ตชื่อนี้ ผูกแท็กกันซ้ำด้วย
--     NOT EXISTS + UNIQUE(user_id, name) และเติมบล็อกเฉพาะโน้ตที่ยังไม่มีบล็อกใดเลย
--     ทุกคำสั่งย้ายเป็น INSERT...SELECT คำสั่งเดียว (atomic) พังกลางทาง rerun แล้วเติมต่อได้
--   - ไม่มี FULLTEXT index ใหม่: CR-2 — ทดลองจริงแล้ว FULLTEXT ของ MariaDB จับคำไทยย่อย
--     ไม่ได้ (ไทยไม่เว้นวรรค ทั้งวลีกลายเป็น token เดียว) การค้นเนื้อหาใช้ LIKE ต่อบัญชี + LIMIT
-- =====================================================

SET NAMES utf8mb4;

-- 1. โยงโน้ต↔โน้ต: from_note_id อ้างโน้ตต้นทางที่มีข้อความ [[, to_note_id คือโน้ตปลายทาง
CREATE TABLE IF NOT EXISTS `note_links` (
  `from_note_id` INT UNSIGNED NOT NULL,
  `to_note_id`   INT UNSIGNED NOT NULL,
  `created_at`   TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`from_note_id`, `to_note_id`),
  INDEX `idx_nlinks_to` (`to_note_id`),
  CONSTRAINT `fk_nlinks_from` FOREIGN KEY (`from_note_id`) REFERENCES `notes`(`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_nlinks_to`   FOREIGN KEY (`to_note_id`)   REFERENCES `notes`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2. โยงโน้ต↔งาน: งานอยู่ใน project_tasks (ของโมดูลโปรเจค) FK CASCADE ทั้งสองฝั่ง
--    ชนิดคอลัมน์ต้องตรงกับ project_tasks.id และ notes.id ซึ่งเป็น INT UNSIGNED ทั้งคู่
CREATE TABLE IF NOT EXISTS `note_task_links` (
  `note_id`    INT UNSIGNED NOT NULL,
  `task_id`    INT UNSIGNED NOT NULL,
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`note_id`, `task_id`),
  INDEX `idx_ntlinks_task` (`task_id`),
  CONSTRAINT `fk_ntlinks_note` FOREIGN KEY (`note_id`) REFERENCES `notes`(`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_ntlinks_task` FOREIGN KEY (`task_id`) REFERENCES `project_tasks`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3. ย้ายจดด่วนเดิม
-- 3.1 โน้ตของแต่ละบัญชีที่มีของเดิม: หัวข้อ "จดด่วนเดิม" วันที่สร้างตามรายการแรกของบัญชีนั้น
--     กันรันซ้ำ: บัญชีที่มีโน้ตชื่อนี้อยู่แล้วข้าม (บัญชีอื่นยังย้ายต่อ)
INSERT INTO `notes` (user_id, title, is_encrypted, pinned, created_at, updated_at)
SELECT q.user_id, 'จดด่วนเดิม', 0, 0, MIN(q.created_at), NOW()
FROM `quick_items` q
WHERE NOT EXISTS (
    SELECT 1 FROM `notes` n WHERE n.user_id = q.user_id AND n.title = 'จดด่วนเดิม'
)
GROUP BY q.user_id;

-- 3.2 แท็ก "จดด่วน" ให้แต่ละบัญชี (มีอยู่แล้วข้าม — UNIQUE(user_id, name) กันไว้แล้ว)
INSERT IGNORE INTO `note_tags` (user_id, name)
SELECT DISTINCT q.user_id, 'จดด่วน' FROM `quick_items` q;

-- 3.3 ผูกแท็กกับโน้ตที่ย้าย (ผูกไว้แล้วข้าม) — กรองชื่อแท็กให้เฉพาะ "จดด่วน"
--     ไม่งั้นจะผูกทุกแท็กของผู้ใช้เข้าโน้ตที่ย้าย (จับได้จากนับ relations หลังรันจริง)
INSERT INTO `note_tag_relations` (note_id, tag_id)
SELECT n.id, t.id
FROM `notes` n
JOIN `note_tags` t ON t.user_id = n.user_id AND t.name = 'จดด่วน'
WHERE n.title = 'จดด่วนเดิม'
  AND NOT EXISTS (
    SELECT 1 FROM `note_tag_relations` r WHERE r.note_id = n.id AND r.tag_id = t.id
);

-- 3.4 บล็อกเช็กลิสต์หนึ่งบล็อกต่อโน้ต รวมทุกแถว quick_items ของบัญชีนั้นเป็นข้อ ๆ
--     เติมเฉพาะโน้ตที่ยังไม่มีบล็อกใดเลย — พังกลางคำสั่ง rerun ได้เพราะคำสั่งเดียว atomic
--     JSON_OBJECT คืน {"text": เนื้อหาเดิม, "checked": true/false} ตามที่ notes.js อ่าน
INSERT INTO `note_blocks` (note_id, type, content, position)
SELECT n.id, 'checklist',
       JSON_ARRAYAGG(JSON_OBJECT('text', q.content, 'checked', q.is_done = 1)),
       0
FROM `quick_items` q
JOIN `notes` n ON n.user_id = q.user_id AND n.title = 'จดด่วนเดิม'
WHERE NOT EXISTS (SELECT 1 FROM `note_blocks` b WHERE b.note_id = n.id)
GROUP BY n.id;
