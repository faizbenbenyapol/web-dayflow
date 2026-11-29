<?php
// =====================================================
// models/NoteLink.php — การโยงระหว่างโน้ตและระหว่างโน้ตกับงาน (โน้ต v2 REQ-N4–N6)
//
// การโยงโน้ต↔โน้ตมาจากข้อความ [[ชื่อโน้ต]] ในบล็อกข้อความเท่านั้น — ตาราง note_links
// เป็น "ข้อมูลเงา" ที่คำนวณใหม่จากเนื้อหาจริงทุกครั้งที่บล็อกถูกบันทึก (กฎเดียวกับ
// project_tasks.status) แก้ข้อความแล้วการโยงเปลี่ยนตาม ลบ [[ ]] ออกการโยงก็หาย
// ส่วนโน้ต↔งานเป็นการเลือกเองผ่านช่อง "โยงงาน" จึงเป็นแถวที่เก็บตรง ๆ ไม่ได้มาจากข้อความ
//
// โน้ตเข้ารหัส: เซิร์ฟเวอร์อ่านเนื้อหาไม่ได้ จึงไม่มีการโยงที่ได้จากข้อความของโน้ตเข้ารหัส
// แต่โน้ตอื่นโยง "เข้าหา" โน้ตเข้ารหัสได้ เพราะชื่อโน้ตไม่ได้ถูกเข้ารหัส (EDGE-N6)
// =====================================================

// ProjectColumnException อยู่ใน ProjectColumn.php autoloader หาจากชื่อคลาสไม่เจอ จึงต้องโหลดเอง
require_once __DIR__ . '/ProjectColumn.php';

class NoteLink
{
    /** รูปแบบการโยงในบล็อกข้อความ: [[ชื่อโน้ต]] — ห้ามมี [ ] ในชื่อ ยาวตามขีดจำกัดหัวข้อ */
    public const LINK_PATTERN = '/\[\[([^\[\]]{1,255})\]\]/u';

    /**
     * คำนวณชุดการโยงของโน้ตจาก [[ ]] ในบล็อกข้อความทุกบล็อก แล้วเขียนทับตารางโยง
     *
     * ชื่อจับคู่แบบตรงเป๊ะ (แยกวรรณยุกต์) เมื่อชื่อซ้ำเลือกโน้ตที่ id น้อยที่สุด
     * และไม่โยงเข้าหาตัวเอง (EDGE-N4, N7)
     *
     * @param int $userId เจ้าของโน้ต
     * @param int $noteId รหัสโน้ต
     */
    public static function syncFromContent(int $userId, int $noteId): void
    {
        $note = Note::getById($noteId, $userId);
        if (!$note || (int)$note['is_encrypted'] === 1) return;   // ข้อความเข้ารหัสอ่านไม่ได้

        $wanted = [];
        foreach (NoteBlock::getForNote($noteId) as $block) {
            if ((string)$block['type'] !== 'text') continue;
            if (!preg_match_all(self::LINK_PATTERN, (string)$block['content'], $m)) continue;
            foreach ($m[1] as $title) {
                $title = trim($title);
                if ($title === '') continue;
                $target = DB::run(
                    'SELECT id FROM notes WHERE user_id = ? AND title = ? AND id <> ? ORDER BY id ASC LIMIT 1',
                    [$userId, $title, $noteId]
                )->fetchColumn();
                if ($target !== false) $wanted[(int)$target] = true;
            }
        }

        // ลบแล้วเขียนใหม่ในธุรกรรมเดียว: หลังจบแล้วตารางตรงกับเนื้อหาจริงเสมอ
        $db = DB::conn();
        $ownsTransaction = !$db->inTransaction();
        if ($ownsTransaction) $db->beginTransaction();
        try {
            DB::run('DELETE FROM note_links WHERE from_note_id = ?', [$noteId]);
            if ($wanted !== []) {
                $values = implode(',', array_map(
                    static fn(int $targetId): string => '(' . $noteId . ',' . $targetId . ')',
                    array_keys($wanted)
                ));
                DB::run('INSERT INTO note_links (from_note_id, to_note_id) VALUES ' . $values);
            }
            if ($ownsTransaction) $db->commit();
        } catch (Throwable $e) {
            if ($ownsTransaction) $db->rollBack();
            throw $e;
        }
    }

    /**
     * โยงงานเข้าโน้ต: โน้ตต้องเป็นของผู้เรียก งานต้องเป็นของโปรเจคที่ผู้เรียกมองเห็น
     * ผูกซ้ำเงียบ ๆ (idempotent) id ที่ไม่มี/ของคนอื่น/ถูกลบตอบ 404 ข้อความเดียวกัน
     *
     * @throws ProjectColumnException 404 เมื่อไม่พบโน้ตหรืองาน
     */
    public static function linkTask(int $userId, int $noteId, int $taskId): void
    {
        if (!Note::getById($noteId, $userId)) {
            throw new ProjectColumnException(404, 'ไม่พบโน้ต');
        }
        $task = DB::run('SELECT id, project_id FROM project_tasks WHERE id = ?', [$taskId])->fetch();
        if (!$task || !Project::getById((int)$task['project_id'], $userId)) {
            throw new ProjectColumnException(404, 'ไม่พบงาน');
        }
        $exists = DB::run(
            'SELECT 1 FROM note_task_links WHERE note_id = ? AND task_id = ?',
            [$noteId, $taskId]
        )->fetchColumn();
        if ($exists !== false) return;
        DB::run('INSERT INTO note_task_links (note_id, task_id) VALUES (?, ?)', [$noteId, $taskId]);
    }

    /**
     * ถอดการโยงงานออกจากโน้ต (แถวไม่มีอยู่แล้วก็จบเงียบ ๆ)
     *
     * @throws ProjectColumnException 404 เมื่อไม่พบโน้ต
     */
    public static function unlinkTask(int $userId, int $noteId, int $taskId): void
    {
        if (!Note::getById($noteId, $userId)) {
            throw new ProjectColumnException(404, 'ไม่พบโน้ต');
        }
        DB::run('DELETE FROM note_task_links WHERE note_id = ? AND task_id = ?', [$noteId, $taskId]);
    }

    /** @return list<array{id: int, title: string, is_encrypted: int}> โน้ตที่โน้ตนี้โยงออกไปหา */
    public static function outgoing(int $userId, int $noteId): array
    {
        return DB::run(
            'SELECT n.id, n.title, n.is_encrypted
             FROM note_links l JOIN notes n ON n.id = l.to_note_id
             WHERE l.from_note_id = ? AND n.user_id = ?
             ORDER BY n.title ASC',
            [$noteId, $userId]
        )->fetchAll();
    }

    /** @return list<array{id: int, title: string}> โน้ตที่โยงมาหาโน้ตนี้ (backlinks) */
    public static function incoming(int $userId, int $noteId): array
    {
        return DB::run(
            'SELECT n.id, n.title
             FROM note_links l JOIN notes n ON n.id = l.from_note_id
             WHERE l.to_note_id = ? AND n.user_id = ?
             ORDER BY n.updated_at DESC, n.id DESC',
            [$noteId, $userId]
        )->fetchAll();
    }

    /** @return list<array{id: int, title: string, project_name: string}> งานที่โยงกับโน้ตนี้ */
    public static function linkedTasks(int $userId, int $noteId): array
    {
        return DB::run(
            "SELECT t.id, t.title, COALESCE(p.name, '') AS project_name
             FROM note_task_links l
             JOIN project_tasks t ON t.id = l.task_id
             LEFT JOIN projects p ON p.id = t.project_id
             WHERE l.note_id = ?
             ORDER BY l.created_at DESC, t.id DESC",
            [$noteId]
        )->fetchAll();
    }

    /** @return list<array{id: int, title: string}> โน้ตของผู้เรียกที่โยงกับงานหนึ่ง (ใช้ในแผนงานโปรเจค) */
    public static function notesForTask(int $userId, int $taskId): array
    {
        return DB::run(
            'SELECT n.id, n.title
             FROM note_task_links l JOIN notes n ON n.id = l.note_id
             WHERE l.task_id = ? AND n.user_id = ?
             ORDER BY n.updated_at DESC, n.id DESC',
            [$taskId, $userId]
        )->fetchAll();
    }
}
