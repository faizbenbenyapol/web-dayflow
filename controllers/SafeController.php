<?php
// =====================================================
// controllers/SafeController.php — API ของตู้เซฟ
//
// เก็บความลับรายบัญชี: ตั้ง PIN/คำถามกู้คืน ปลดล็อกด้วย PIN หรือคำตอบ
// และ CRUD รายการ ส่วนการเข้ารหัสอยู่ใน Safe / SafeItem
// =====================================================

require_once ROOT . '/models/Safe.php';
require_once ROOT . '/models/SafeItem.php';

class SafeController
{
    /** หน้าตู้เซฟ: ตั้ง PIN ปลดล็อก กู้คืน และรายการที่เข้ารหัส */
    public function index(): void
    {
        $pageTitle  = 'เซฟ';
        $pageStyle  = 'safe';
        $pageScript = 'safe';

        require ROOT . '/views/layout/header.php';
        require ROOT . '/views/safe/index.php';
        require ROOT . '/views/layout/footer.php';
    }

    /** รูปแบบ PIN: ตัวเลขหกหลักเท่านั้น (EDGE-3) */
    private function validPin(mixed $value): string
    {
        if (!is_string($value) || !preg_match('/^\d{6}$/', $value)) {
            Response::json(['error' => 'PIN ต้องเป็นตัวเลข 6 หลัก'], 422);
        }
        return $value;
    }

    /**
     * คืน DK เมื่อตู้ปลดล็อกอยู่ หรือตอบ 423 เมื่อล็อก (EDGE-5)
     */
    private function dataKey(): string
    {
        $dk = Safe::activeKey(Auth::userId());
        if ($dk === null) {
            Response::json(['error' => 'ตู้เซฟล็อกอยู่', 'locked' => true], 423);
        }
        return $dk;
    }

    /**
     * คำตอบ 404 แบบเดียวกันทั้ง id ของคนอื่นและ id ที่ไม่มีอยู่ (EDGE-6)
     */
    private function itemNotFound(): never
    {
        Response::json(['error' => 'ไม่พบรายการนี้'], 404);
    }

    // --- สถานะ/ตั้งค่า/ปลดล็อก ---

    public function apiStatus(): void
    {
        Response::json(Safe::status(Auth::userId()));
    }

    public function apiSetup(): void
    {
        $userId = Auth::userId();

        if (Safe::settings($userId) !== null) {
            Response::json(['error' => 'บัญชีนี้ตั้งตู้เซฟไว้แล้ว'], 409);
        }

        $pin     = $this->validPin(Request::rawInput('pin', ''));
        $confirm = (string)Request::rawInput('pin_confirm', '');
        if ($pin !== $confirm) {
            Response::json(['error' => 'PIN ทั้งสองช่องไม่ตรงกัน'], 422);
        }

        $question = trim((string)Request::input('question', ''));
        if ($question === '') Response::json(['error' => 'กรุณากรอกคำถามกู้คืน'], 422);
        if (mb_strlen($question) > 255) Response::json(['error' => 'คำถามกู้คืนยาวเกิน 255 ตัวอักษร'], 422);

        // คำตอบ normalize ด้วยฟังก์ชันเดียวกับตอนกู้คืน (REQ-14)
        $answer = Safe::normaliseAnswer((string)Request::rawInput('answer', ''));
        if ($answer === '') Response::json(['error' => 'กรุณากรอกคำตอบกู้คืน'], 422);
        if (mb_strlen($answer) > 255) Response::json(['error' => 'คำตอบกู้คืนยาวเกิน 255 ตัวอักษร'], 422);

        $hintText = trim((string)Request::input('hint', ''));
        if (mb_strlen($hintText) > 255) Response::json(['error' => 'คำใบ้ยาวเกิน 255 ตัวอักษร'], 422);
        $hint = $hintText === '' ? null : $hintText;

        try {
            Safe::createSettings($userId, $pin, $question, $answer, $hint);
        } catch (PDOException $e) {
            if ($e->getCode() === '23000') {
                Response::json(['error' => 'บัญชีนี้ตั้งตู้เซฟไว้แล้ว'], 409);
            }
            throw $e;
        }

        Response::json(Safe::status($userId), 201);
    }

    public function apiUnlock(): void
    {
        $pin    = $this->validPin(Request::rawInput('pin', ''));
        $result = Safe::unlock(Auth::userId(), $pin);

        $status = (int)($result['status'] ?? 500);
        unset($result['status']);
        if ($status !== 200) Response::json($result, $status);

        Response::json(['unlocked' => true, 'seconds_left' => Safe::UNLOCK_TTL]);
    }

    public function apiLock(): void
    {
        Safe::lock();
        Response::json(['ok' => true]);
    }

    // --- กู้คืนด้วยคำถาม ---

    public function apiRecoverCheck(): void
    {
        $answer = (string)Request::rawInput('answer', '');
        if (trim($answer) === '') {
            Response::json(['error' => 'กรุณากรอกคำตอบ'], 422);
        }

        $result = Safe::checkAnswer(Auth::userId(), $answer);
        $status = (int)($result['status'] ?? 500);
        unset($result['status']);
        if ($status !== 200) Response::json($result, $status);

        Response::json(['ok' => true]);
    }

    public function apiRecoverPin(): void
    {
        $userId = Auth::userId();
        $dk     = Safe::recoverKey($userId);
        if ($dk === null) {
            Response::json(['error' => 'ต้องผ่านคำถามกู้คืนก่อน'], 403);
        }

        $pin     = $this->validPin(Request::rawInput('pin', ''));
        $confirm = (string)Request::rawInput('pin_confirm', '');
        if ($pin !== $confirm) {
            Response::json(['error' => 'PIN ทั้งสองช่องไม่ตรงกัน'], 422);
        }

        $ok = Safe::rewrapPin($userId, $pin, $dk);
        if (!$ok) {
            sodium_memzero($dk);
            Response::json(['error' => 'ไม่พบการตั้งค่าตู้เซฟ'], 409);
        }

        Safe::clearRecover();
        Safe::setUnlocked($userId, $dk);
        sodium_memzero($dk);

        Response::json(['ok' => true, 'unlocked' => true, 'seconds_left' => Safe::UNLOCK_TTL]);
    }

    public function apiReset(): void
    {
        if (Request::input('confirm', false) !== true) {
            Response::json(['error' => 'ต้องยืนยันการล้างตู้เซฟ'], 422);
        }

        Safe::reset(Auth::userId());
        Response::json(['ok' => true]);
    }

    // --- รายการในตู้ ---

    public function apiItems(): void
    {
        $dk    = $this->dataKey();
        $items = SafeItem::listForUser(Auth::userId(), $dk);

        Safe::slide();
        sodium_memzero($dk);

        Response::json(['items' => $items]);
    }

    public function apiItemSecret(string $id): void
    {
        $dk    = $this->dataKey();
        $itemId = (int)$id;
        if ($itemId <= 0) {
            sodium_memzero($dk);
            $this->itemNotFound();
        }

        $secret = SafeItem::secret($itemId, Auth::userId(), $dk);
        if ($secret === null) {
            sodium_memzero($dk);
            $this->itemNotFound();
        }

        Safe::slide();
        sodium_memzero($dk);

        Response::json(['secret' => $secret]);
    }

    public function apiItemCreate(): void
    {
        $dk   = $this->dataKey();
        $name = trim((string)Request::input('name', ''));
        $this->validateName($name);

        $kind = (string)Request::input('kind', 'password');
        $this->validateKind($kind);

        $secret = (string)Request::rawInput('secret', '');
        if ($secret === '') Response::json(['error' => 'กรุณากรอกความลับ'], 422);
        if (mb_strlen($secret) > 4000) Response::json(['error' => 'ความลับยาวเกิน 4,000 ตัวอักษร'], 422);

        $fields = $this->fieldsFromRequest();
        $fields['secret'] = $secret;
        $id = SafeItem::create(Auth::userId(), $name, $kind, $fields, $dk);

        Safe::slide();
        sodium_memzero($dk);

        Response::json(['ok' => true, 'id' => $id], 201);
    }

    public function apiItemUpdate(string $id): void
    {
        $dk     = $this->dataKey();
        $itemId = (int)$id;
        if ($itemId <= 0) {
            sodium_memzero($dk);
            $this->itemNotFound();
        }

        $name = trim((string)Request::input('name', ''));
        $this->validateName($name);

        $kind = (string)Request::input('kind', 'password');
        $this->validateKind($kind);

        $fields = $this->fieldsFromRequest();

        // ส่ง secret มาเท่านั้นจึงจะเปลี่ยน; ไม่ส่ง = คงความลับเดิม
        $body = Request::json();
        if (array_key_exists('secret', $body)) {
            $secret = (string)Request::rawInput('secret', '');
            if ($secret === '') Response::json(['error' => 'กรุณากรอกความลับ'], 422);
            if (mb_strlen($secret) > 4000) Response::json(['error' => 'ความลับยาวเกิน 4,000 ตัวอักษร'], 422);
            $fields['secret'] = $secret;
        }

        $ok = SafeItem::update($itemId, Auth::userId(), $name, $kind, $fields, $dk);
        if (!$ok) {
            sodium_memzero($dk);
            $this->itemNotFound();
        }

        Safe::slide();
        sodium_memzero($dk);

        Response::json(['ok' => true]);
    }

    public function apiItemDelete(string $id): void
    {
        $dk     = $this->dataKey();
        $itemId = (int)$id;
        if ($itemId <= 0) {
            sodium_memzero($dk);
            $this->itemNotFound();
        }

        if (!SafeItem::delete($itemId, Auth::userId())) {
            sodium_memzero($dk);
            $this->itemNotFound();
        }

        Safe::slide();
        sodium_memzero($dk);

        Response::json(['ok' => true]);
    }

    // --- ตัวช่วยตรวจค่า ---

    private function validateName(string $name): void
    {
        if ($name === '') Response::json(['error' => 'กรุณากรอกชื่อรายการ'], 422);
        if (mb_strlen($name) > 120) Response::json(['error' => 'ชื่อรายการยาวเกิน 120 ตัวอักษร'], 422);
    }

    private function validateKind(string $kind): void
    {
        if (!in_array($kind, SafeItem::KINDS, true)) {
            Response::json(['error' => 'ชนิดรายการไม่ถูกต้อง'], 422);
        }
    }

    /**
     * ฟิลด์ที่เข้ารหัส (ยกเว้น secret) พร้อมตรวจความยาว
     *
     * @return array{username: string, url: string, note: string}
     */
    private function fieldsFromRequest(): array
    {
        $username = trim((string)Request::input('username', ''));
        if (mb_strlen($username) > 255) Response::json(['error' => 'ชื่อผู้ใช้ยาวเกิน 255 ตัวอักษร'], 422);

        $url = trim((string)Request::input('url', ''));
        if ($url !== '' && (!preg_match('#^https?://#i', $url) || mb_strlen($url) > 500)) {
            Response::json(['error' => 'URL ต้องขึ้นต้นด้วย http:// หรือ https:// และยาวไม่เกิน 500 ตัวอักษร'], 422);
        }

        $note = (string)Request::rawInput('note', '');
        if (mb_strlen($note) > 2000) Response::json(['error' => 'โน้ตยาวเกิน 2,000 ตัวอักษร'], 422);

        return ['username' => $username, 'url' => $url, 'note' => $note];
    }
}
