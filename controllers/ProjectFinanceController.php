<?php
// =====================================================
// controllers/ProjectFinanceController.php — เครื่องมือบัญชีของโปรเจกต์
// (โปรเจกต์ v2 เฟส P3): งบต่อหมวด ค่าใช้จ่าย ใบเสร็จ สมุดรายชื่อ
// ใบเสนอราคา/ใบแจ้งหนี้ การรับเงิน โลโก้ผู้ออกเอกสาร และหน้าพิมพ์ A4
//
// สิทธิ์ตามตารางหัวข้อ 6 ของสเปก: ดูได้ทุกคนในโปรเจกต์ · สร้าง/แก้ค่าใช้จ่าย
// ร่าง เอกสาร รายชื่อ = สมาชิกขึ้นไป · อนุมัติค่าใช้จ่าย เริ่ม/ยกเลิกเอกสาร
// รับเงิน = ผู้ดูแลขึ้นไป (อนุมัติของตัวเองได้เฉพาะเจ้าของ) · ตั้งค่างบ ผู้ออก
// เอกสาร โลโก้ = ผู้ดูแลขึ้นไป
//
// แขกลิงก์แชร์ (REQ-P11): โปรเจกต์บัญชีค่าเริ่มต้นไม่เห็นจำนวนเงิน — payload
// ของแขกส่งเฉพาะเมื่อเจ้าของเปิด "แชร์ตัวเลขเงินด้วย" (share_show_money)
// และแขกเขียนอะไรไม่ได้ทุกทาง หน้าพิมพ์สำหรับทีมเท่านั้น
// =====================================================

class ProjectFinanceController
{
    use ProjectAccess;

    /**
     * ส่งข้อความของ ProjectColumnException ออกเป็น JSON ด้วยรหัสเดิม
     *
     * @param ProjectColumnException $e ข้อยกเว้นที่ model โยนขณะถือ lock
     */
    private static function fail(ProjectColumnException $e): never
    {
        Response::json(['error' => $e->getMessage()], $e->httpStatus);
    }

    /**
     * โหลดโปรเจกต์บัญชีและตรวจว่าแขกเห็นเงินได้หรือไม่
     * (REQ-P11: ค่าเริ่มต้นแขกไม่เห็น จนกว่าเจ้าของจะเปิด share_show_money)
     *
     * @param string $id รหัสโปรเจกต์จาก URL
     * @return array<string, mixed> โปรเจกต์
     */
    private function loadFinanceProject(string $id): array
    {
        $project = $this->loadProject((int)$id);
        if (Auth::userId() <= 0 && empty($project['share_show_money'])) {
            Response::json(['error' => 'ลิงก์แชร์นี้ไม่เปิดข้อมูลเงิน'], 404);
        }
        return $project;
    }

    /**
     * ปิดทุกทางเขียนของแขกลิงก์แชร์ในโมดูลเงิน (REQ-P11 + กฎ D-5 ของเฟสนี้):
     * แขกอ่านได้อย่างเดียวเมื่อเจ้าของเปิด "แชร์ตัวเลขเงินด้วย" เขียนไม่ได้ทุก endpoint
     *
     * @param string $message ข้อความบอกแขกว่าทำสิ่งนี้ไม่ได้
     */
    private function denyGuestWrites(string $message): void
    {
        if (Auth::userId() <= 0) {
            Response::json(['error' => $message], 403);
        }
    }

    /**
     * GET /api/projects/{id}/finance — ข้อมูลบัญชีทั้งก้อนของโปรเจกต์
     * สมุดรายชื่อลูกค้าไม่ออกทางลิงก์แชร์ทุกกรณี (ข้อมูลส่วนบุคคล — สเปกหัวข้อ 6)
     *
     * @param string $id รหัสโปรเจกต์จาก URL
     */
    public function apiSummary(string $id): void
    {
        $project = $this->loadFinanceProject($id);
        $projectId = (int)$project['id'];

        $data = [
            'budgets' => ProjectFinance::listBudgets($projectId),
            'expenses' => ProjectFinance::listExpenses($projectId),
            'documents' => ProjectDocument::listForProject($projectId),
            'issuer' => [
                'name' => $project['issuer_name'] ?? null,
                'address' => $project['issuer_address'] ?? null,
                'tax_id' => $project['issuer_tax_id'] ?? null,
                'branch' => $project['issuer_branch'] ?? null,
                'has_logo' => !empty($project['issuer_logo_file_id']),
            ],
            'share_show_money' => (bool)($project['share_show_money'] ?? false),
        ];
        if (Auth::userId() > 0) {
            $data['contacts'] = ProjectFinance::listContacts($projectId);
        }
        Response::json($data);
    }

    /* ── หมวดงบประมาณ (REQ-F1) ── */

    /**
     * POST /api/projects/{id}/budgets {name, budget?} — ผู้ดูแลขึ้นไป
     *
     * @param string $id รหัสโปรเจกต์จาก URL
     */
    public function apiBudgetCreate(string $id): void
    {
        $project = $this->loadProject((int)$id);
        $this->requireRole($project, 'admin', 'จัดการงบประมาณ');
        $projectId = (int)$project['id'];

        try {
            $created = ProjectFinance::createCategory($projectId, Request::json()['name'] ?? null, Request::json()['budget'] ?? null);
        } catch (ProjectColumnException $e) {
            self::fail($e);
        }
        ProjectActivity::log($projectId, Auth::userId(), 'เพิ่มหมวดงบ "' . $created['name'] . '"');
        Response::json(['ok' => true, 'id' => $created['id']], 201);
    }

    /**
     * PUT /api/projects/budgets/{bid} — ผู้ดูแลขึ้นไป
     *
     * @param string $bid รหัสหมวดจาก URL
     */
    public function apiBudgetUpdate(string $bid): void
    {
        [$project] = $this->loadCategory((int)$bid);
        $this->requireRole($project, 'admin', 'จัดการงบประมาณ');

        try {
            ProjectFinance::updateCategory((int)$project['id'], (int)$bid, Request::json());
        } catch (ProjectColumnException $e) {
            self::fail($e);
        }
        Response::json(['ok' => true]);
    }

    /**
     * DELETE /api/projects/budgets/{bid} — ผู้ดูแลขึ้นไป
     *
     * @param string $bid รหัสหมวดจาก URL
     */
    public function apiBudgetDelete(string $bid): void
    {
        [$project] = $this->loadCategory((int)$bid);
        $this->requireRole($project, 'admin', 'จัดการงบประมาณ');

        try {
            $name = ProjectFinance::deleteCategory((int)$project['id'], (int)$bid);
        } catch (ProjectColumnException $e) {
            self::fail($e);
        }
        ProjectActivity::log((int)$project['id'], Auth::userId(), 'ลบหมวดงบ "' . $name . '"');
        Response::json(['ok' => true]);
    }

    /**
     * โหลดหมวดงบและโปรเจกต์เจ้าของ พร้อมปิดด้วย 404 เมื่อมองไม่เห็น
     *
     * @param int $bid รหัสหมวดงบ
     * @return array{0: array<string, mixed>, 1: array<string, mixed>} [โปรเจกต์, หมวด]
     */
    private function loadCategory(int $bid): array
    {
        $category = DB::run('SELECT * FROM project_budget_categories WHERE id = ?', [$bid])->fetch();
        $project = $category ? Project::getById((int)$category['project_id'], Auth::userId()) : null;
        if (!$category || !$project) {
            Response::json(['error' => 'ไม่พบหมวดงบ'], 404);
        }
        return [$project, $category];
    }

    /* ── ค่าใช้จ่าย (REQ-F2) ── */

    /**
     * POST /api/projects/{id}/expenses — สมาชิกขึ้นไป (ร่าง)
     *
     * @param string $id รหัสโปรเจกต์จาก URL
     */
    public function apiExpenseCreate(string $id): void
    {
        $project = $this->loadProject((int)$id);
        $this->denyGuestWrites('ลิงก์แชร์เพิ่มค่าใช้จ่ายไม่ได้');
        $this->requireRole($project, 'member', 'เพิ่มค่าใช้จ่าย');
        $projectId = (int)$project['id'];
        $userId = Auth::userId();

        try {
            $expenseId = ProjectFinance::createExpense($projectId, $userId, Request::json());
        } catch (ProjectColumnException $e) {
            self::fail($e);
        }
        Response::json(['ok' => true, 'id' => $expenseId], 201);
    }

    /**
     * PUT /api/projects/expenses/{eid} — แก้ร่าง (สมาชิกขึ้นไป)
     *
     * @param string $eid รหัสค่าใช้จ่ายจาก URL
     */
    public function apiExpenseUpdate(string $eid): void
    {
        [$project, $expense] = $this->loadExpense((int)$eid);
        $this->denyGuestWrites('ลิงก์แชร์แก้ค่าใช้จ่ายไม่ได้');
        $this->requireRole($project, 'member', 'แก้ค่าใช้จ่าย');

        try {
            ProjectFinance::updateExpense((int)$project['id'], (int)$expense['id'], Request::json());
        } catch (ProjectColumnException $e) {
            self::fail($e);
        }
        Response::json(['ok' => true]);
    }

    /**
     * POST /api/projects/expenses/{eid}/state {action, personal_entry?}
     * action: submit (สมาชิกขึ้นไป) / approve / reject / pay (ผู้ดูแลขึ้นไป,
     * อนุมัติของตัวเองได้เฉพาะเจ้าของ — REQ-F2)
     *
     * @param string $eid รหัสค่าใช้จ่ายจาก URL
     */
    public function apiExpenseState(string $eid): void
    {
        [$project, $expense] = $this->loadExpense((int)$eid);
        $userId = Auth::userId();
        $this->denyGuestWrites('ลิงก์แชร์เปลี่ยนขั้นค่าใช้จ่ายไม่ได้');

        $action = (string)(Request::json()['action'] ?? '');
        $toState = match ($action) {
            'submit' => 'pending',
            'approve' => 'approved',
            'reject' => 'rejected',
            'pay' => 'paid',
            default => '',
        };
        if ($toState === '') {
            Response::json(['error' => 'การกระทำไม่ถูกต้อง'], 422);
        }
        if ($toState === 'pending') {
            // ส่งขออนุมัติ = สมาชิกขึ้นไป ผู้ดูดูอย่างเดียว (ตารางหัวข้อ 6 ของสเปก)
            $this->requireRole($project, 'member', 'ส่งขออนุมัติค่าใช้จ่าย');
        } else {
            // อนุมัติ/ไม่อนุมัติ/จ่าย = ผู้ดูแลขึ้นไป (gate อนุมัติของตัวเองอยู่ใน model)
            $this->requireRole($project, 'admin', 'อนุมัติค่าใช้จ่าย');
        }

        try {
            $result = ProjectFinance::changeExpenseState(
                (int)$project['id'],
                (int)$expense['id'],
                $toState,
                $userId,
                $project,
                (bool)(Request::json()['personal_entry'] ?? false)
            );
        } catch (ProjectColumnException $e) {
            self::fail($e);
        }

        // ทุกการเปลี่ยนขั้นบันทึกว่าใครทำเมื่อไหร่ (REQ-F2) — บรรทัดลับเมื่อเป็นเรื่องเงินของทีม
        $label = ProjectFinance::EXPENSE_STATE_LABELS[$toState];
        ProjectActivity::log(
            (int)$project['id'],
            $userId,
            'ค่าใช้จ่าย "' . $expense['title'] . '" เปลี่ยนเป็น ' . $label,
            null,
            $toState !== 'pending'
        );
        Response::json(['ok' => true, 'state' => $result['state'], 'finance_entry_id' => $result['finance_entry_id']]);
    }

    /**
     * DELETE /api/projects/expenses/{eid} — ผู้สร้างหรือผู้ดูแล เฉพาะร่าง/rejected
     *
     * @param string $eid รหัสค่าใช้จ่ายจาก URL
     */
    public function apiExpenseDelete(string $eid): void
    {
        [$project, $expense] = $this->loadExpense((int)$eid);
        $this->denyGuestWrites('ลิงก์แชร์ลบค่าใช้จ่ายไม่ได้');
        $userId = Auth::userId();
        $isAdmin = !empty($project['is_owner']) || ($project['user_role'] ?? '') === 'Admin';

        try {
            ProjectFinance::deleteExpense((int)$project['id'], (int)$expense['id'], $userId, $isAdmin);
        } catch (ProjectColumnException $e) {
            self::fail($e);
        }
        Response::json(['ok' => true]);
    }

    /**
     * โหลดค่าใช้จ่ายและโปรเจกต์เจ้าของ พร้อมปิดด้วย 404 เมื่อมองไม่เห็น
     * (แขกไม่เห็นค่าใช้จ่าย เว้นแต่เจ้าของเปิดแชร์ตัวเลขเงิน)
     *
     * @param int $eid รหัสค่าใช้จ่าย
     * @return array{0: array<string, mixed>, 1: array<string, mixed>} [โปรเจกต์, ค่าใช้จ่าย]
     */
    private function loadExpense(int $eid): array
    {
        $expense = DB::run('SELECT * FROM project_expenses WHERE id = ?', [$eid])->fetch();
        $project = $expense ? Project::getById((int)$expense['project_id'], Auth::userId()) : null;
        if (!$expense || !$project) {
            Response::json(['error' => 'ไม่พบค่าใช้จ่าย'], 404);
        }
        if (Auth::userId() <= 0 && empty($project['share_show_money'])) {
            Response::json(['error' => 'ลิงก์แชร์นี้ไม่เปิดข้อมูลเงิน'], 404);
        }
        return [$project, $expense];
    }

    /* ── ใบเสร็จ (REQ-F3) ── */

    /**
     * POST /api/projects/expenses/{eid}/receipts — อัปโหลดใบเสร็จ (สมาชิกขึ้นไป)
     * เก็บในคลังของผู้อัปโหลด โฟลเดอร์ "ใบเสร็จ · <ชื่อโปรเจกต์>" ตามแบบไฟล์แนบงาน
     *
     * @param string $eid รหัสค่าใช้จ่ายจาก URL
     */
    public function apiReceiptUpload(string $eid): void
    {
        [$project, $expense] = $this->loadExpense((int)$eid);
        $this->denyGuestWrites('ลิงก์แชร์แนบใบเสร็จไม่ได้');
        $this->requireRole($project, 'member', 'แนบใบเสร็จ');
        $upload = FileStore::acceptUpload($_FILES['file'] ?? null);

        $userId = Auth::userId();
        $store = FileStore::forUser($userId);
        try {
            $folderId = $this->receiptFolder($store, $userId, (string)$project['name']);
            $fileId = $store->upload($upload['tmp'], $upload['name'], $upload['mime'], $upload['size'], $folderId);
        } catch (DriveError $e) {
            $store->failDrive($e);
        } catch (RuntimeException) {
            Response::json(['error' => 'บันทึกไฟล์ไม่สำเร็จ'], 500);
        }
        if (!ProjectFinance::linkReceiptIfRoom((int)$project['id'], (int)$expense['id'], $fileId, $userId)) {
            Response::json(['error' => 'ใบเสร็จของรายการนี้เต็ม (' . ProjectFinance::MAX_RECEIPTS . ' ไฟล์)'], 409);
        }
        Response::json(['ok' => true, 'file_id' => $fileId], 201);
    }

    /**
     * GET /api/projects/expenses/{eid}/receipts/{fid} — ดู/ดาวน์โหลดใบเสร็จ
     * ทีมในโปรเจกต์เท่านั้น แขกไม่เห็นแม้เปิดแชร์ตัวเลขเงิน (REQ-P11)
     *
     * @param string $eid รหัสค่าใช้จ่ายจาก URL
     * @param string $fid รหัสไฟล์จาก URL
     */
    public function apiReceiptDownload(string $eid, string $fid): never
    {
        [$project, $expense] = $this->loadExpense((int)$eid);
        $this->denyGuestWrites('ลิงก์แชร์ไม่เปิดใบเสร็จ');
        $this->requireRole($project, 'member', 'ดูใบเสร็จ');
        $file = ProjectFinance::findReceiptFile((int)$expense['id'], (int)$fid);
        if (!$file || (!$file['file_path'] && !$file['drive_id'])) {
            Response::json(['error' => 'ไม่พบไฟล์'], 404);
        }
        FileStore::send($file, [
            'Content-Type: ' . ($file['mime_type'] ?: 'application/octet-stream'),
            'Content-Disposition: ' . contentDisposition((string)$file['name']),
            'X-Content-Type-Options: nosniff',
            'Cache-Control: no-store',
        ]);
    }

    /**
     * DELETE /api/projects/expenses/{eid}/receipts/{fid} — ถอดใบเสร็จ
     * ผู้แนบถอดของตัวเองได้ ผู้ดูแลขึ้นไปถอดได้ทุกใบ
     *
     * @param string $eid รหัสค่าใช้จ่ายจาก URL
     * @param string $fid รหัสไฟล์จาก URL
     */
    public function apiReceiptDelete(string $eid, string $fid): void
    {
        [$project, $expense] = $this->loadExpense((int)$eid);
        $userId = Auth::userId();
        $this->denyGuestWrites('ลิงก์แชร์ถอดใบเสร็จไม่ได้');
        $this->requireRole($project, 'member', 'แนบใบเสร็จ');
        $file = ProjectFinance::findReceiptFile((int)$expense['id'], (int)$fid);
        if (!$file) {
            Response::json(['error' => 'ไม่พบไฟล์'], 404);
        }
        $isAdmin = !empty($project['is_owner']) || ($project['user_role'] ?? '') === 'Admin';
        if (!$isAdmin && (int)($file['added_by'] ?? 0) !== $userId) {
            Response::json(['error' => 'คุณไม่มีสิทธิ์ถอดใบเสร็จนี้'], 403);
        }
        ProjectFinance::unlinkReceipt((int)$expense['id'], (int)$fid);
        Response::json(['ok' => true]);
    }

    /**
     * โฟลเดอร์ "ใบเสร็จ · <ชื่อโปรเจกต์>" ในคลังของผู้แนบ (แบบเดียวกับไฟล์แนบงาน)
     *
     * @param FileStore $store ที่เก็บของผู้แนบ
     * @param int $userId ผู้แนบ
     * @param string $projectName ชื่อโปรเจกต์
     * @return int รหัสโฟลเดอร์
     */
    private function receiptFolder(FileStore $store, int $userId, string $projectName): int
    {
        $name = 'ใบเสร็จ · ' . mb_substr($projectName, 0, 200);
        $id = DB::run(
            "SELECT id FROM files WHERE user_id = ? AND parent_id IS NULL AND type = 'folder' AND name COLLATE utf8mb4_bin = ? LIMIT 1",
            [$userId, $name]
        )->fetchColumn();
        return $id !== false ? (int)$id : $store->createFolder($name, null);
    }

    /* ── สมุดรายชื่อ (REQ-F4) ── */

    /**
     * POST /api/projects/{id}/contacts — สมาชิกขึ้นไป
     * ข้อมูลส่วนบุคคลเห็นเฉพาะคนในโปรเจกต์ แขกไม่เห็นและเขียนไม่ได้เสมอ
     *
     * @param string $id รหัสโปรเจกต์จาก URL
     */
    public function apiContactCreate(string $id): void
    {
        $project = $this->loadProject((int)$id);
        $this->denyGuestWrites('ลิงก์แชร์จัดการรายชื่อไม่ได้');
        $this->requireRole($project, 'member', 'จัดการรายชื่อ');
        $projectId = (int)$project['id'];

        try {
            $contactId = ProjectFinance::createContact($projectId, Request::json());
        } catch (ProjectColumnException $e) {
            self::fail($e);
        }
        Response::json(['ok' => true, 'id' => $contactId], 201);
    }

    /**
     * PUT /api/projects/contacts/{cid} — สมาชิกขึ้นไป
     *
     * @param string $cid รหัสรายชื่อจาก URL
     */
    public function apiContactUpdate(string $cid): void
    {
        [$project] = $this->loadContact((int)$cid);
        $this->denyGuestWrites('ลิงก์แชร์จัดการรายชื่อไม่ได้');
        $this->requireRole($project, 'member', 'จัดการรายชื่อ');

        try {
            ProjectFinance::updateContact((int)$project['id'], (int)$cid, Request::json());
        } catch (ProjectColumnException $e) {
            self::fail($e);
        }
        Response::json(['ok' => true]);
    }

    /**
     * DELETE /api/projects/contacts/{cid} — สมาชิกขึ้นไป เอกสารที่เคยเลือก
     * ยังอยู่แต่ไม่มีผู้ซื้อ/ผู้ขาย (ตาม FK)
     *
     * @param string $cid รหัสรายชื่อจาก URL
     */
    public function apiContactDelete(string $cid): void
    {
        [$project] = $this->loadContact((int)$cid);
        $this->denyGuestWrites('ลิงก์แชร์จัดการรายชื่อไม่ได้');
        $this->requireRole($project, 'member', 'จัดการรายชื่อ');

        try {
            ProjectFinance::deleteContact((int)$project['id'], (int)$cid);
        } catch (ProjectColumnException $e) {
            self::fail($e);
        }
        Response::json(['ok' => true]);
    }

    /**
     * โหลดรายชื่อและโปรเจกต์เจ้าของ พร้อมปิดด้วย 404 เมื่อมองไม่เห็น
     * (สมุดรายชื่อไม่ออกทางลิงก์แชร์เสมอ — ข้อมูลส่วนบุคคล)
     *
     * @param int $cid รหัสรายชื่อ
     * @return array{0: array<string, mixed>, 1: array<string, mixed>} [โปรเจกต์, รายชื่อ]
     */
    private function loadContact(int $cid): array
    {
        $contact = DB::run('SELECT * FROM project_contacts WHERE id = ?', [$cid])->fetch();
        $project = $contact ? Project::getById((int)$contact['project_id'], Auth::userId()) : null;
        if (!$contact || !$project || Auth::userId() <= 0) {
            Response::json(['error' => 'ไม่พบรายชื่อ'], 404);
        }
        return [$project, $contact];
    }

    /* ── เอกสารขาย (REQ-F6–F9) ── */

    /**
     * POST /api/projects/{id}/documents — สมาชิกขึ้นไป (ร่าง ยังไม่มีเลข)
     *
     * @param string $id รหัสโปรเจกต์จาก URL
     */
    public function apiDocumentCreate(string $id): void
    {
        $project = $this->loadFinanceProject($id);
        $this->denyGuestWrites('ลิงก์แชร์สร้างเอกสารไม่ได้');
        $this->requireRole($project, 'member', 'สร้างเอกสาร');
        $projectId = (int)$project['id'];
        $userId = Auth::userId();

        try {
            $docId = ProjectDocument::createDraft($projectId, $userId, Request::json());
        } catch (ProjectColumnException $e) {
            self::fail($e);
        }
        Response::json(['ok' => true, 'id' => $docId], 201);
    }

    /**
     * PUT /api/projects/documents/{did} — แก้ร่างทุกช่อง / เอกสารที่ออกแล้ว
     * แก้ได้เฉพาะหมายเหตุและวันครบกำหนด (EDGE-F2)
     *
     * @param string $did รหัสเอกสารจาก URL
     */
    public function apiDocumentUpdate(string $did): void
    {
        [$project, $document] = $this->loadDocument((int)$did);
        $this->denyGuestWrites('ลิงก์แชร์แก้เอกสารไม่ได้');
        $this->requireRole($project, 'member', 'แก้เอกสาร');

        try {
            ProjectDocument::updateDraft((int)$project['id'], (int)$document['id'], Request::json());
        } catch (ProjectColumnException $e) {
            self::fail($e);
        }
        Response::json(['ok' => true]);
    }

    /**
     * DELETE /api/projects/documents/{did} — ลบได้เฉพาะร่าง (REQ-F7)
     *
     * @param string $did รหัสเอกสารจาก URL
     */
    public function apiDocumentDelete(string $did): void
    {
        [$project, $document] = $this->loadDocument((int)$did);
        $this->denyGuestWrites('ลิงก์แชร์ลบเอกสารไม่ได้');
        $this->requireRole($project, 'member', 'ลบเอกสาร');

        try {
            ProjectDocument::deleteDraft((int)$project['id'], (int)$document['id']);
        } catch (ProjectColumnException $e) {
            self::fail($e);
        }
        Response::json(['ok' => true]);
    }

    /**
     * POST /api/projects/documents/{did}/issue {issue_date?} — ผู้ดูแลขึ้นไป
     * ออกเลขรันต่อโปรเจกต์-ชนิด-ปีพ.ศ. (REQ-F7, EDGE-F1, EDGE-F4)
     *
     * @param string $did รหัสเอกสารจาก URL
     */
    public function apiDocumentIssue(string $did): void
    {
        [$project, $document] = $this->loadDocument((int)$did);
        $this->denyGuestWrites('ลิงก์แชร์ออกเอกสารไม่ได้');
        $userId = Auth::userId();
        $this->requireRole($project, 'admin', 'ออกเอกสาร');

        try {
            $result = ProjectDocument::issue((int)$project['id'], (int)$document['id'], $userId, Request::json());
        } catch (ProjectColumnException $e) {
            self::fail($e);
        }
        ProjectActivity::log((int)$project['id'], $userId, 'ออกเอกสารเลขที่ ' . $result['doc_number']);
        Response::json(['ok' => true, 'doc_number' => $result['doc_number'], 'issue_date' => $result['issue_date']]);
    }

    /**
     * POST /api/projects/documents/{did}/sent — ทำเครื่องหมายส่งแล้ว (ผู้ดูแลขึ้นไป)
     *
     * @param string $did รหัสเอกสารจาก URL
     */
    public function apiDocumentSent(string $did): void
    {
        [$project, $document] = $this->loadDocument((int)$did);
        $this->denyGuestWrites('ลิงก์แชร์เปลี่ยนสถานะเอกสารไม่ได้');
        $this->requireRole($project, 'admin', 'เปลี่ยนสถานะเอกสาร');

        try {
            ProjectDocument::markSent((int)$project['id'], (int)$document['id']);
        } catch (ProjectColumnException $e) {
            self::fail($e);
        }
        Response::json(['ok' => true]);
    }

    /**
     * POST /api/projects/documents/{did}/cancel — ผู้ดูแลขึ้นไป (REQ-F7)
     * เอกสารที่ออกแล้วลบไม่ได้ ยกเลิกเฉย ๆ และเลขยังอยู่
     *
     * @param string $did รหัสเอกสารจาก URL
     */
    public function apiDocumentCancel(string $did): void
    {
        [$project, $document] = $this->loadDocument((int)$did);
        $this->denyGuestWrites('ลิงก์แชร์ยกเลิกเอกสารไม่ได้');
        $userId = Auth::userId();
        $this->requireRole($project, 'admin', 'ยกเลิกเอกสาร');

        try {
            ProjectDocument::cancel((int)$project['id'], (int)$document['id'], $userId);
        } catch (ProjectColumnException $e) {
            self::fail($e);
        }
        ProjectActivity::log((int)$project['id'], $userId, 'ยกเลิกเอกสาร ' . ($document['doc_number'] ?? ''));
        Response::json(['ok' => true]);
    }

    /**
     * POST /api/projects/documents/{did}/convert — แปลงใบเสนอราคาเป็นใบแจ้งหนี้
     * ร่าง (REQ-F8) สมาชิกขึ้นไป
     *
     * @param string $did รหัสใบเสนอราคาจาก URL
     */
    public function apiDocumentConvert(string $did): void
    {
        [$project, $document] = $this->loadDocument((int)$did);
        $this->denyGuestWrites('ลิงก์แชร์แปลงเอกสารไม่ได้');
        $userId = Auth::userId();
        $this->requireRole($project, 'member', 'แปลงเอกสาร');

        try {
            $newId = ProjectDocument::convertToInvoice((int)$project['id'], (int)$document['id'], $userId);
        } catch (ProjectColumnException $e) {
            self::fail($e);
        }
        Response::json(['ok' => true, 'id' => $newId], 201);
    }

    /**
     * POST /api/projects/documents/{did}/payments {amount, personal_entry?}
     * ผู้ดูแลขึ้นไป ยอดเกินค้างไม่รับ (EDGE-F3) ติ๊กลงรายรับส่วนตัวได้ (REQ-F11)
     *
     * @param string $did รหัสเอกสารจาก URL
     */
    public function apiPaymentCreate(string $did): void
    {
        [$project, $document] = $this->loadDocument((int)$did);
        $this->denyGuestWrites('ลิงก์แชร์รับเงินไม่ได้');
        $this->requireRole($project, 'admin', 'รับเงิน');
        $userId = Auth::userId();

        try {
            $result = ProjectDocument::addPayment(
                (int)$project['id'],
                (int)$document['id'],
                $userId,
                Request::json()['amount'] ?? null,
                (bool)(Request::json()['personal_entry'] ?? false)
            );
        } catch (ProjectColumnException $e) {
            self::fail($e);
        }
        Response::json(['ok' => true, 'paid_amount' => $result['paid_amount'], 'outstanding' => $result['outstanding']]);
    }

    /**
     * DELETE /api/projects/documents/{did}/payments/{pid} — ผู้ดูแลขึ้นไป
     * รายการรายรับส่วนตัวที่เคยส่งไปถูกลบตาม (REQ-F11)
     *
     * @param string $did รหัสเอกสารจาก URL
     * @param string $pid รหัสการรับเงินจาก URL
     */
    public function apiPaymentDelete(string $did, string $pid): void
    {
        [$project, $document] = $this->loadDocument((int)$did);
        $this->denyGuestWrites('ลิงก์แชร์ยกเลิกการรับเงินไม่ได้');
        $this->requireRole($project, 'admin', 'ยกเลิกการรับเงิน');

        try {
            ProjectDocument::deletePayment((int)$project['id'], (int)$document['id'], (int)$pid);
        } catch (ProjectColumnException $e) {
            self::fail($e);
        }
        Response::json(['ok' => true]);
    }

    /**
     * โหลดเอกสารและโปรเจกต์เจ้าของ พร้อมปิดด้วย 404 เมื่อมองไม่เห็น
     * (แขกเห็นเอกสารเฉพาะเมื่อเจ้าของเปิดแชร์ตัวเลขเงิน — REQ-P11)
     *
     * @param int $did รหัสเอกสาร
     * @return array{0: array<string, mixed>, 1: array<string, mixed>} [โปรเจกต์, เอกสาร]
     */
    private function loadDocument(int $did): array
    {
        $document = DB::run('SELECT * FROM project_documents WHERE id = ?', [$did])->fetch();
        $project = $document ? Project::getById((int)$document['project_id'], Auth::userId()) : null;
        if (!$document || !$project) {
            Response::json(['error' => 'ไม่พบเอกสาร'], 404);
        }
        if (Auth::userId() <= 0 && empty($project['share_show_money'])) {
            Response::json(['error' => 'ลิงก์แชร์นี้ไม่เปิดข้อมูลเงิน'], 404);
        }
        return [$project, $document];
    }

    /* ── ผู้ออกเอกสาร (REQ-F5) + สวิตช์แชร์ตัวเลขเงิน (REQ-P11) ── */

    /**
     * PUT /api/projects/{id}/issuer — ผู้ดูแลขึ้นไป
     * body {issuer_name?, issuer_address?, issuer_tax_id?, issuer_branch?, share_show_money?}
     *
     * @param string $id รหัสโปรเจกต์จาก URL
     */
    public function apiIssuerUpdate(string $id): void
    {
        $project = $this->loadProject((int)$id);
        $this->requireRole($project, 'admin', 'ตั้งค่าผู้ออกเอกสาร');
        $projectId = (int)$project['id'];

        $input = Request::json();
        $sets = [];
        $params = [];
        foreach (['issuer_name' => 120, 'issuer_address' => 255, 'issuer_branch' => 60] as $key => $max) {
            if (array_key_exists($key, $input)) {
                $value = is_string($input[$key]) ? trim($input[$key]) : '';
                if (mb_strlen($value) > $max) {
                    Response::json(['error' => 'ข้อมูลผู้ออกเอกสารยาวได้ไม่เกิน ' . $max . ' ตัวอักษร'], 422);
                }
                $sets[] = "`$key` = ?";
                $params[] = $value === '' ? null : $value;
            }
        }
        if (array_key_exists('issuer_tax_id', $input)) {
            $taxId = is_string($input['issuer_tax_id']) ? preg_replace('/[\s\-]/', '', $input['issuer_tax_id']) ?? '' : '';
            if ($taxId !== '' && !preg_match('/^\d{13}$/', $taxId)) {
                Response::json(['error' => 'เลขผู้เสียภาษีต้องเป็นตัวเลข 13 หลัก'], 422);
            }
            $sets[] = 'issuer_tax_id = ?';
            $params[] = $taxId === '' ? null : $taxId;
        }
        if (array_key_exists('share_show_money', $input)) {
            $sets[] = 'share_show_money = ?';
            $params[] = !empty($input['share_show_money']) ? 1 : 0;
        }
        if ($sets === []) {
            Response::json(['error' => 'ไม่มีข้อมูลสำหรับแก้ไข'], 400);
        }
        $params[] = $projectId;
        DB::run('UPDATE projects SET ' . implode(', ', $sets) . ' WHERE id = ?', $params);
        Response::json(['ok' => true]);
    }

    /**
     * POST /api/projects/{id}/logo — อัปโหลดโลโก้ผู้ออกเอกสาร (ผู้ดูแลขึ้นไป)
     * เก็บในคลังของผู้อัปโหลด โฟลเดอร์ "โลโก้" (REQ-F5)
     *
     * @param string $id รหัสโปรเจกต์จาก URL
     */
    public function apiLogoUpload(string $id): void
    {
        $project = $this->loadProject((int)$id);
        $this->requireRole($project, 'admin', 'ตั้งค่าโลโก้');
        $upload = FileStore::acceptUpload($_FILES['file'] ?? null);
        if (!in_array($upload['mime'], ['image/png', 'image/jpeg', 'image/webp'], true)) {
            Response::json(['error' => 'โลโก้รับเฉพาะ PNG JPEG หรือ WebP'], 422);
        }

        $userId = Auth::userId();
        $store = FileStore::forUser($userId);
        try {
            $folderId = $this->logoFolder($store, $userId);
            $fileId = $store->upload($upload['tmp'], $upload['name'], $upload['mime'], $upload['size'], $folderId);
        } catch (DriveError $e) {
            $store->failDrive($e);
        } catch (RuntimeException) {
            Response::json(['error' => 'บันทึกไฟล์ไม่สำเร็จ'], 500);
        }
        DB::run('UPDATE projects SET issuer_logo_file_id = ? WHERE id = ?', [$fileId, (int)$project['id']]);
        Response::json(['ok' => true, 'file_id' => $fileId], 201);
    }

    /**
     * GET /api/projects/{id}/logo — ส่งไฟล์โลโก้ (ทีมในโปรเจกต์; หน้าพิมพ์ใช้เส้นนี้)
     *
     * @param string $id รหัสโปรเจกต์จาก URL
     */
    public function apiLogoDownload(string $id): never
    {
        $project = $this->loadProject((int)$id);
        $logoId = (int)($project['issuer_logo_file_id'] ?? 0);
        if ($logoId <= 0) {
            Response::json(['error' => 'ยังไม่มีโลโก้'], 404);
        }
        $file = FileModel::getById($logoId, Auth::userId());
        if (!$file || (!$file['file_path'] && !$file['drive_id'])) {
            Response::json(['error' => 'ไม่พบไฟล์โลโก้'], 404);
        }
        FileStore::send($file, [
            'Content-Type: ' . ($file['mime_type'] ?: 'application/octet-stream'),
            'Cache-Control: private, max-age=3600',
        ]);
    }

    /**
     * โฟลเดอร์ "โลโก้" ในคลังของผู้อัปโหลด
     *
     * @param FileStore $store ที่เก็บของผู้อัปโหลด
     * @param int $userId ผู้อัปโหลด
     * @return int รหัสโฟลเดอร์
     */
    private function logoFolder(FileStore $store, int $userId): int
    {
        $name = 'โลโก้';
        $id = DB::run(
            "SELECT id FROM files WHERE user_id = ? AND parent_id IS NULL AND type = 'folder' AND name COLLATE utf8mb4_bin = ? LIMIT 1",
            [$userId, $name]
        )->fetchColumn();
        return $id !== false ? (int)$id : $store->createFolder($name, null);
    }

    /* ── หน้าพิมพ์ A4 (REQ-F10) ── */

    /**
     * GET /projects/print/{did} — หน้าพิมพ์เอกสาร A4 สำหรับสั่งพิมพ์/บันทึก PDF
     * ผ่านเบราว์เซอร์ (สเปก: ไม่ใช้ไลบรารีฝั่งเซิร์ฟเวอร์) เปิดได้เฉพาะทีมในโปรเจกต์
     *
     * @param string $did รหัสเอกสารจาก URL
     */
    public function printView(string $did): void
    {
        [$project, $document] = $this->loadDocument((int)$did);
        $this->denyGuestWrites('หน้าพิมพ์เปิดเฉพาะทีมในโปรเจกต์');
        if ((string)$document['state'] === 'draft') {
            // ร่างยังไม่มีเลขและยอด freeze ให้พิมพ์จากเอกสารที่ออกแล้ว
            Response::json(['error' => 'ร่างเอกสารยังพิมพ์ไม่ได้ กด "ออกเอกสาร" ก่อน'], 422);
        }
        $projectId = (int)$project['id'];
        $document = ProjectDocument::findShaped($projectId, (int)$document['id']);
        if ($document === null) {
            Response::json(['error' => 'ไม่พบเอกสาร'], 404);
        }

        $issuer = [
            'name' => $project['issuer_name'] ?? null,
            'address' => $project['issuer_address'] ?? null,
            'tax_id' => $project['issuer_tax_id'] ?? null,
            'branch' => $project['issuer_branch'] ?? null,
            'has_logo' => !empty($project['issuer_logo_file_id']),
            'logo_url' => !empty($project['issuer_logo_file_id'])
                ? APP_URL . '/api/projects/' . $projectId . '/logo' : null,
        ];

        // หน้าพิมพ์ไม่ใช้ layout ของแอป (REQ-F10: ไม่มีเมนูแอป)
        require ROOT . '/views/projects/print.php';
    }
}
