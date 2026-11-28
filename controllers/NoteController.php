<?php
// =====================================================
// controllers/NoteController.php
// =====================================================

require_once ROOT . '/models/Note.php';
require_once ROOT . '/models/NoteBlock.php';
require_once ROOT . '/models/NoteLink.php';
require_once ROOT . '/core/TelegramService.php';

class NoteController
{
    private const BLOCK_TYPES = ['text', 'link', 'checklist'];

    private function validateTitle(mixed $title): string
    {
        // A list would be cast to the word "Array" and saved as the title.
        if (is_array($title)) Response::json(['error' => 'ชื่อโน้ตไม่ถูกต้อง'], 422);
        $title = trim((string)$title);
        if ($title === '') $title = 'ไม่มีชื่อ';
        if (mb_strlen($title) > 255) Response::json(['error' => 'ชื่อโน้ตยาวเกิน 255 ตัวอักษร'], 422);
        return $title;
    }

    private function validateBlock(string $type, mixed $content): array
    {
        if (!in_array($type, self::BLOCK_TYPES, true)) Response::json(['error' => 'ประเภทบล็อกไม่ถูกต้อง'], 422);
        if (is_array($content) || is_object($content)) {
            $content = json_encode($content, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        $content = (string)$content;
        if (mb_strlen($content) > 1000000) Response::json(['error' => 'เนื้อหาโน้ตใหญ่เกินไป'], 422);
        return [$type, $content];
    }

    public function index(): void
    {
        $pageTitle  = 'โน้ต';
        $pageStyle  = 'notes';
        $pageScript = 'notes';

        $userId = Auth::userId();
        $tags   = Note::getUserTags($userId);

        require ROOT . '/views/layout/header.php';
        require ROOT . '/views/notes/index.php';
        require ROOT . '/views/layout/footer.php';
    }

    public function editor(string $id): void
    {
        $pageTitle  = Auth::isReadOnly() ? 'โน้ต' : 'แก้ไขโน้ต';
        $pageStyle  = 'notes';
        $pageScript = 'notes';

        $userId = Auth::userId();
        $note   = Note::getById((int)$id, $userId);

        if (!$note) Response::abort(404, 'ไม่พบโน้ต');

        require ROOT . '/views/layout/header.php';
        require ROOT . '/views/notes/editor.php';
        require ROOT . '/views/layout/footer.php';
    }

    // --- API ---

    public function apiList(): void
    {
        $userId = Auth::userId();
        $search = Request::query('search', '');
        $tagId  = (int)Request::query('tag', 0);
        $notes  = Note::listForUser($userId, $search, $tagId);
        Response::json(['notes' => $notes]);
    }

    public function apiCreate(): void
    {
        $userId    = Auth::userId();
        $title     = Request::input('title', 'ไม่มีชื่อ');
        $title     = $this->validateTitle($title);
        $encrypted = (bool)Request::input('is_encrypted', false);
        $password  = Request::rawInput('password', '');

        if ($encrypted && empty($password)) {
            Response::json(['error' => 'กรุณากำหนดรหัสผ่านสำหรับโน้ตที่เข้ารหัส'], 422);
        }

        $id = Note::create($userId, $title, $encrypted, $password);
        $note = Note::getById($id, $userId);
        $msg = TelegramService::formatMessage(
            "📝 โน้ตใหม่ถูกสร้างขึ้น",
            [
                'หัวข้อ' => htmlspecialchars($title),
                'ประเภท' => $encrypted ? 'เข้ารหัส' : 'ปกติ'
            ]
        );
        TelegramService::sendNotification($userId, 'note', $msg);

        Response::json(['ok' => true, 'note' => Note::publicFields($note)], 201);
    }

    /**
     * จดด่วน: ข้อความก้อนเดียวกลายเป็นโน้ตจริง (โน้ต v2 REQ-N1)
     *
     * บรรทัดแรกเป็นหัวข้อ (ตัดที่ 255 ตัวตามระบบเดิม) บรรทัดที่เหลือเป็นบล็อกข้อความ
     * แท็ก "จดด่วน" ผูกให้อัตโนมัติ (syncTags สร้างแท็กครั้งแรกเอง) โหมดอ่านอย่างเดียว
     * และแขกลิงก์แชร์ (userId 0) จดไม่ได้ (403) ข้อความว่างตอบ 422 (EDGE-N1, N3)
     * ค่าที่ส่งมาเป็น list เข้ามาได้สถานะว่างจึงตอบ 422 เดียวกัน ไม่กลายเป็น "Array"
     */
    public function apiQuickCreate(): void
    {
        if (Auth::isReadOnly() || Auth::userId() <= 0) {
            Response::json(['error' => 'โหมดอ่านอย่างเดียวจดโน้ตไม่ได้'], 403);
        }
        $userId = Auth::userId();

        $text = trim((string)Request::input('text', ''));
        if ($text === '') Response::json(['error' => 'กรุณาพิมพ์ข้อความก่อนจด'], 422);
        if (mb_strlen($text) > 5000) Response::json(['error' => 'ข้อความยาวเกิน 5,000 ตัวอักษร'], 422);

        [$title, $body] = self::splitQuickText($text);
        if ($title === '') $title = 'ไม่มีชื่อ';

        $id = Note::create($userId, $title, false, '');
        Note::syncTags($id, ['จดด่วน'], $userId);
        if ($body !== '') NoteBlock::create($id, 'text', $body);

        $msg = TelegramService::formatMessage(
            "📝 จดด่วนถูกเก็บเป็นโน้ต",
            ['หัวข้อ' => htmlspecialchars($title)]
        );
        TelegramService::sendNotification($userId, 'note', $msg);

        Response::json(['ok' => true, 'id' => $id, 'title' => $title], 201);
    }

    /**
     * หน้ารับข้อความที่แชร์เข้าแอปจากมือถือ (PWA share target, REQ-N1)
     *
     * เป็นแค่ที่ยืนให้ช่องจดด่วนเปิดพร้อมข้อความที่ส่งมา — notes-quick.js อ่าน
     * ?text= เพื่อเติมช่อง แล้วล้าง query ออกจาก URL กันรีเฟรชแล้วเปิดซ้ำ
     */
    public function shareCapture(): void
    {
        $pageTitle = 'จดด่วน';
        $pageStyle = 'notes';

        require ROOT . '/views/layout/header.php';
        require ROOT . '/views/notes/share_capture.php';
        require ROOT . '/views/layout/footer.php';
    }

    /**
     * แยกข้อความจดด่วนเป็นหัวข้อ (บรรทัดแรก) และเนื้อหา (ที่เหลือ)
     *
     * @param string $text ข้อความที่ trim แล้ว
     * @return array{0: string, 1: string} หัวข้อ (ตัดที่ 255) และเนื้อหา (ว่างได้)
     */
    private static function splitQuickText(string $text): array
    {
        $lines = preg_split('/\r\n|\r|\n/', $text) ?: [];
        $title = trim((string)($lines[0] ?? ''));
        $body  = trim(implode("\n", array_slice($lines, 1)));
        return [mb_substr($title, 0, 255), $body];
    }

    public function apiUpdate(string $id): void
    {
        $userId = Auth::userId();
        $noteId = (int)$id;
        $note   = Note::getById($noteId, $userId);
        if (!$note) Response::json(['error' => 'ไม่พบโน้ต'], 404);

        $data = [];
        $body = Request::json();
        if (array_key_exists('title', $body))  $data['title']  = $this->validateTitle($body['title']);
        if (array_key_exists('pinned', $body)) $data['pinned'] = !empty($body['pinned']) ? 1 : 0;

        Note::update($noteId, $userId, $data);

        // Sync tags
        if (array_key_exists('tags', $body)) {
            Note::syncTags($noteId, (array)$body['tags'], $userId);
        }

        Response::json(['ok' => true]);
    }

    public function apiDelete(string $id): void
    {
        $userId = Auth::userId();
        if (!Note::delete((int)$id, $userId)) {
            Response::json(['error' => 'ไม่พบโน้ต'], 404);
        }
        Response::json(['ok' => true]);
    }

    public function apiVerify(string $id): void
    {
        $userId   = Auth::userId();
        $noteId   = (int)$id;
        $note     = Note::getById($noteId, $userId);
        if (!$note) Response::json(['error' => 'ไม่พบโน้ต'], 404);

        $password = Request::rawInput('password', '');
        if (!Note::verifyPassword($note, $password)) {
            Response::json(['error' => 'รหัสผ่านไม่ถูกต้อง'], 401);
        }

        // Return decrypted blocks
        $blocks = NoteBlock::getForNote($noteId);
        foreach ($blocks as &$block) {
            $block['content'] = NoteBlock::decrypt($block['content'], $password, $note['encrypt_salt']) ?? '';
        }
        Response::json(['ok' => true, 'blocks' => $blocks]);
    }

    public function apiTags(): void
    {
        $userId = Auth::userId();
        Response::json(['tags' => Note::getUserTags($userId)]);
    }

    public function apiTagCreate(): void
    {
        $userId = Auth::userId();
        $name   = Request::input('name', '');
        if (!$name) Response::json(['error' => 'กรุณากรอกชื่อแท็ก'], 422);

        $id = NoteTag::create($userId, $name);
        Response::json(['ok' => true, 'id' => $id], 201);
    }

    public function apiTagUpdate(string $id): void
    {
        $userId = Auth::userId();
        $name   = Request::input('name', '');
        if (!$name) Response::json(['error' => 'กรุณากรอกชื่อแท็ก'], 422);

        $renamed = NoteTag::update((int)$id, $userId, $name);
        if ($renamed === null) Response::json(['error' => 'ไม่พบแท็ก'], 404);
        if (!$renamed) Response::json(['error' => 'ชื่อแท็กนี้มีอยู่แล้ว'], 422);
        Response::json(['ok' => true]);
    }

    public function apiTagDelete(string $id): void
    {
        $userId = Auth::userId();
        if (!NoteTag::delete((int)$id, $userId)) {
            Response::json(['error' => 'ไม่พบแท็ก'], 404);
        }
        Response::json(['ok' => true]);
    }

    // --- Block endpoints ---

    public function apiBlocksList(string $id): void
    {
        $userId = Auth::userId();
        $noteId = (int)$id;
        $note   = Note::getById($noteId, $userId);
        if (!$note) Response::json(['error' => 'ไม่พบโน้ต'], 404);

        if ($note['is_encrypted']) {
            Response::json(['error' => 'โน้ตนี้เข้ารหัสอยู่ กรุณาใส่รหัสผ่านก่อน'], 403);
        }

        $blocks = NoteBlock::getForNote($noteId);
        Response::json(['blocks' => $blocks]);
    }

    public function apiBlockCreate(string $id): void
    {
        $userId  = Auth::userId();
        $noteId  = (int)$id;
        $note    = Note::getById($noteId, $userId);
        if (!$note) Response::json(['error' => 'ไม่พบโน้ต'], 404);

        [$type, $content] = $this->validateBlock(
            (string)Request::input('type', 'text'),
            Request::list('content') ?? Request::rawInput('content', '')
        );

        if ($note['is_encrypted']) {
            $password = Request::rawInput('password', '');
            if ($password === '') Response::json(['error' => 'กรุณาใส่รหัสผ่านของโน้ต'], 422);
            $content  = NoteBlock::encrypt($content, $password, $note['encrypt_salt']);
        }

        $bid = NoteBlock::create($noteId, $type, $content);
        // เนื้อหาเปลี่ยน ชุดการโยง [[ ]] ของโน้ตต้องคำนวณใหม่ (โน้ตเข้ารหัสข้ามใน model)
        NoteLink::syncFromContent($userId, $noteId);
        Response::json(['ok' => true, 'id' => $bid], 201);
    }

    public function apiBlockUpdate(string $id, string $bid): void
    {
        $userId  = Auth::userId();
        $noteId  = (int)$id;
        $blockId = (int)$bid;
        $note    = Note::getById($noteId, $userId);
        if (!$note) Response::json(['error' => 'ไม่พบโน้ต'], 404);

        [$type, $content] = $this->validateBlock(
            (string)Request::input('type', 'text'),
            Request::list('content') ?? Request::rawInput('content', '')
        );

        if ($note['is_encrypted']) {
            $password = Request::rawInput('password', '');
            if ($password === '') Response::json(['error' => 'กรุณาใส่รหัสผ่านของโน้ต'], 422);
            $content  = NoteBlock::encrypt($content, $password, $note['encrypt_salt']);
        }

        NoteBlock::update($blockId, $noteId, $type, $content);
        NoteLink::syncFromContent($userId, $noteId);
        Response::json(['ok' => true]);
    }

    public function apiBlockDelete(string $id, string $bid): void
    {
        $userId  = Auth::userId();
        $noteId  = (int)$id;
        $blockId = (int)$bid;
        $note    = Note::getById($noteId, $userId);
        if (!$note) Response::json(['error' => 'ไม่พบโน้ต'], 404);

        NoteBlock::delete($blockId, $noteId);
        NoteLink::syncFromContent($userId, $noteId);
        Response::json(['ok' => true]);
    }

    public function apiBlockReorder(string $id): void
    {
        $userId = Auth::userId();
        $noteId = (int)$id;
        $note   = Note::getById($noteId, $userId);
        if (!$note) Response::json(['error' => 'ไม่พบโน้ต'], 404);

        $items = Request::json()['items'] ?? [];
        NoteBlock::reorder($noteId, $items);
        Response::json(['ok' => true]);
    }

    /**
     * GET /api/notes/{id}/links — ข้อมูลการโยงทั้งหมดของโน้ต (REQ-N4–N6)
     *
     * outgoing = โน้ตที่โน้ตนี้โยงออกไปหา, incoming = โน้ตที่โยงมาหา (backlinks),
     * tasks = งานที่ผูกไว้ คืนให้เฉพาะเจ้าของโน้ต แผงหน้าจอแสดงเฉพาะหลังปลดล็อก
     * โน้ตเข้ารหัส (REQ-N5) — ฝั่ง client กับข้อมูลของตัวเองเท่านั้น
     */
    public function apiLinks(string $id): void
    {
        $userId = Auth::userId();
        $noteId = (int)$id;
        if (!Note::getById($noteId, $userId)) Response::json(['error' => 'ไม่พบโน้ต'], 404);

        Response::json([
            'outgoing' => NoteLink::outgoing($userId, $noteId),
            'incoming' => NoteLink::incoming($userId, $noteId),
            'tasks'    => NoteLink::linkedTasks($userId, $noteId),
        ]);
    }

    /**
     * POST /api/notes/{id}/tasks — โยงงานเข้ากับโน้ต (REQ-N6)
     *
     * รับ task_id งานต้องอยู่ในโปรเจคที่ผู้เรียกมองเห็น ผูกซ้ำได้เงียบ ๆ
     * id ของงานอื่น/ที่ลบแล้วตอบ 404 ข้อความเดียวกัน (EDGE-N8)
     */
    public function apiTaskLinkCreate(string $id): void
    {
        $userId = Auth::userId();
        $noteId = (int)$id;
        if (!Note::getById($noteId, $userId)) Response::json(['error' => 'ไม่พบโน้ต'], 404);

        $taskId = (int)Request::input('task_id', 0);
        if ($taskId <= 0) Response::json(['error' => 'รหัสงานไม่ถูกต้อง'], 422);

        try {
            NoteLink::linkTask($userId, $noteId, $taskId);
        } catch (ProjectColumnException $e) {
            Response::json(['error' => $e->getMessage()], $e->httpStatus);
        }
        Response::json(['ok' => true]);
    }

    /**
     * DELETE /api/notes/{id}/tasks/{tid} — ถอดการโยงงานออกจากโน้ต
     */
    public function apiTaskLinkDelete(string $id, string $tid): void
    {
        $userId = Auth::userId();
        $noteId = (int)$id;
        if (!Note::getById($noteId, $userId)) Response::json(['error' => 'ไม่พบโน้ต'], 404);

        try {
            NoteLink::unlinkTask($userId, $noteId, (int)$tid);
        } catch (ProjectColumnException $e) {
            Response::json(['error' => $e->getMessage()], $e->httpStatus);
        }
        Response::json(['ok' => true]);
    }

    /**
     * GET /api/notes/by-task/{tid} — โน้ตของผู้เรียกที่โยงกับงานหนึ่ง
     *
     * ใช้ในแผงงานของโปรเจค (REQ-N6 อีกฝั่ง) กรองด้วย user_id ของผู้เรียกเสมอ
     * จึงเห็นเฉพาะโน้ตของตัวเอง งานของคนอื่นคืนรายการว่าง ไม่รั่วอะไร
     */
    public function apiNotesByTask(string $tid): void
    {
        $userId = Auth::userId();
        if ($userId <= 0) Response::json(['notes' => []]);
        Response::json(['notes' => NoteLink::notesForTask($userId, (int)$tid)]);
    }
}
