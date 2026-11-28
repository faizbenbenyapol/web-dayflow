<?php
// =====================================================
// models/ProjectFinance.php — หมวดงบ ค่าใช้จ่าย ใบเสร็จ และสมุดรายชื่อ
// ของโปรเจกต์บัญชีและการเงิน (โปรเจกต์ v2 เฟส P3)
//
// กฎเงิน (สเปกหัวข้อ 6): ทุกจำนวนเป็น DECIMAL(12,2) ปัดครึ่งขึ้น (half-up)
// ที่ระดับค่า — ใช้ ProjectCampaign::checkedMoney ตรวจเหมือนกัน
// ขั้นค่าใช้จ่าย (REQ-F2): draft → pending → approved/rejected → paid
// สมาชิกอนุมัติของตัวเองไม่ได้ เจ้าของอนุมัติของตัวเองได้ (ใช้คนเดียว)
// "ใช้จริง" ของงบนับเฉพาะ state approved และ paid
// ใบเสร็จ (REQ-F3) เก็บไฟล์ในคลังของผู้แนบตามแบบไฟล์แนบงานของ P0b
// สมุดรายชื่อ (REQ-F4) เห็นเฉพาะคนในโปรเจกต์ ไม่ออกทางลิงก์แชร์
// =====================================================

// ProjectColumnException อยู่ใน ProjectColumn.php autoloader หาจากชื่อคลาสไม่เจอ จึงต้องโหลดเอง
require_once __DIR__ . '/ProjectColumn.php';
require_once __DIR__ . '/ProjectCampaign.php';

class ProjectFinance
{
    /** จำนวนใบเสร็จสูงสุดต่อค่าใช้จ่ายหนึ่งรายการ */
    public const MAX_RECEIPTS = 10;

    /** ขั้นของค่าใช้จ่ายที่รับได้ (ตรงกับ ENUM ของ project_expenses.state) */
    public const EXPENSE_STATES = ['draft', 'pending', 'approved', 'rejected', 'paid'];

    /** ชื่อภาษาไทยของขั้นค่าใช้จ่าย ใช้ในป้ายหน้าจอและบรรทัดประวัติ */
    public const EXPENSE_STATE_LABELS = [
        'draft' => 'ร่าง', 'pending' => 'รออนุมัติ', 'approved' => 'อนุมัติแล้ว',
        'rejected' => 'ไม่อนุมัติ', 'paid' => 'จ่ายแล้ว',
    ];

    /* ── หมวดงบประมาณ (REQ-F1) ── */

    /**
     * หมวดงบทั้งหมดของโปรเจกต์ พร้อม "ใช้จริง" ที่นับเฉพาะค่าใช้จ่ายอนุมัติ/จ่ายแล้ว
     *
     * @param int $projectId รหัสโปรเจกต์
     * @return list<array<string, mixed>>
     */
    public static function listBudgets(int $projectId): array
    {
        $rows = DB::run(
            "SELECT c.id, c.name, c.budget,
                    COALESCE(SUM(CASE WHEN e.state IN ('approved','paid') THEN e.amount END), 0) AS spent
             FROM project_budget_categories c
             LEFT JOIN project_expenses e ON e.category_id = c.id
             WHERE c.project_id = ?
             GROUP BY c.id, c.name, c.budget, c.sort
             ORDER BY c.sort, c.id",
            [$projectId]
        )->fetchAll();

        return array_map(static fn(array $row): array => [
            'id' => (int)$row['id'],
            'name' => (string)$row['name'],
            'budget' => $row['budget'] === null ? null : (string)$row['budget'],
            'spent' => (string)$row['spent'],
        ], $rows);
    }

    /**
     * ชื่อหมวดที่ทำความสะอาดแล้ว: NBSP เป็นช่องว่าง ตัดหัวท้าย ยาวไม่เกิน 60
     *
     * @param mixed $raw ค่าที่ client ส่งมา
     * @return string ชื่อที่ตรวจแล้ว
     * @throws ProjectColumnException 422 เมื่อว่างหรือยาวเกิน
     */
    private static function checkedName(mixed $raw, string $label): string
    {
        if (!is_string($raw)) {
            throw new ProjectColumnException(422, $label . 'ไม่ถูกต้อง');
        }
        $name = trim(str_replace("\xC2\xA0", ' ', $raw));
        if ($name === '') {
            throw new ProjectColumnException(422, 'กรุณาระบุ' . $label);
        }
        if (mb_strlen($name) > 60) {
            throw new ProjectColumnException(422, $label . 'ยาวได้ไม่เกิน 60 ตัวอักษร');
        }
        return $name;
    }

    /**
     * เพิ่มหมวดงบ (ผู้ดูแลขึ้นไป — ตารางสิทธิ์: ตั้งค่าโปรเจกต์ งบ)
     *
     * @param int $projectId รหัสโปรเจกต์
     * @param mixed $rawName ชื่อหมวด
     * @param mixed $rawBudget งบ (ค่าว่าง = ยังไม่ตั้ง)
     * @return array{id: int, name: string}
     * @throws ProjectColumnException 422 เมื่อชื่อซ้ำ/ว่าง หรืองบผิดกฎ
     */
    public static function createCategory(int $projectId, mixed $rawName, mixed $rawBudget): array
    {
        $name = self::checkedName($rawName, 'ชื่อหมวดงบ');
        $budget = ProjectCampaign::checkedMoney($rawBudget, 'งบประมาณ');

        /** @var array{id: int, name: string} $created */
        $created = ProjectColumn::locked($projectId, static function () use ($projectId, $name, $budget): array {
            $exists = DB::run(
                'SELECT 1 FROM project_budget_categories WHERE project_id = ? AND name COLLATE utf8mb4_bin = ? LIMIT 1',
                [$projectId, $name]
            )->fetchColumn();
            if ($exists) {
                throw new ProjectColumnException(422, 'มีหมวดงบชื่อนี้อยู่แล้ว');
            }
            $sort = (int)DB::run(
                'SELECT COALESCE(MAX(sort), -1) + 1 FROM project_budget_categories WHERE project_id = ?',
                [$projectId]
            )->fetchColumn();
            DB::run(
                'INSERT INTO project_budget_categories (project_id, name, budget, sort) VALUES (?, ?, ?, ?)',
                [$projectId, $name, $budget, $sort]
            );
            return ['id' => (int)DB::conn()->lastInsertId(), 'name' => $name];
        });
        return $created;
    }

    /**
     * แก้หมวดงบ: ชื่อและ/หรืองบ เขียนเฉพาะคีย์ที่ส่งมา
     *
     * @param int $projectId รหัสโปรเจกต์
     * @param int $id รหัสหมวด
     * @param array<string, mixed> $input คีย์ที่ส่งมา (name, budget)
     * @throws ProjectColumnException 404 เมื่อไม่พบ / 422 เมื่อค่าผิดกฎ
     */
    public static function updateCategory(int $projectId, int $id, array $input): void
    {
        $name = array_key_exists('name', $input) ? self::checkedName($input['name'], 'ชื่อหมวดงบ') : null;
        $budget = array_key_exists('budget', $input) ? ProjectCampaign::checkedMoney($input['budget'], 'งบประมาณ') : null;

        ProjectColumn::locked($projectId, static function () use ($projectId, $id, $name, $budget): void {
            $exists = DB::run(
                'SELECT id FROM project_budget_categories WHERE id = ? AND project_id = ?',
                [$id, $projectId]
            )->fetchColumn();
            if (!$exists) {
                throw new ProjectColumnException(404, 'ไม่พบหมวดงบ');
            }
            if ($name !== null) {
                $dupe = DB::run(
                    'SELECT 1 FROM project_budget_categories WHERE project_id = ? AND name COLLATE utf8mb4_bin = ? AND id <> ? LIMIT 1',
                    [$projectId, $name, $id]
                )->fetchColumn();
                if ($dupe) {
                    throw new ProjectColumnException(422, 'มีหมวดงบชื่อนี้อยู่แล้ว');
                }
            }
            if ($name !== null) {
                DB::run('UPDATE project_budget_categories SET name = ? WHERE id = ? AND project_id = ?', [$name, $id, $projectId]);
            }
            if ($budget !== null) {
                DB::run('UPDATE project_budget_categories SET budget = ? WHERE id = ? AND project_id = ?', [$budget, $id, $projectId]);
            }
        });
    }

    /**
     * ลบหมวดงบ ค่าใช้จ่ายที่ผูกไว้ยังอยู่แต่ไม่มีหมวด (ตาม FK)
     *
     * @param int $projectId รหัสโปรเจกต์
     * @param int $id รหัสหมวด
     * @return string ชื่อที่ลบ
     * @throws ProjectColumnException 404 เมื่อไม่พบ
     */
    public static function deleteCategory(int $projectId, int $id): string
    {
        /** @var string $name */
        $name = ProjectColumn::locked($projectId, static function () use ($projectId, $id): string {
            $name = DB::run(
                'SELECT name FROM project_budget_categories WHERE id = ? AND project_id = ?',
                [$id, $projectId]
            )->fetchColumn();
            if ($name === false) {
                throw new ProjectColumnException(404, 'ไม่พบหมวดงบ');
            }
            DB::run('DELETE FROM project_budget_categories WHERE id = ? AND project_id = ?', [$id, $projectId]);
            return (string)$name;
        });
        return $name;
    }

    /* ── ค่าใช้จ่าย (REQ-F2) ── */

    /**
     * ค่าใช้จ่ายทั้งหมดของโปรเจกต์ พร้อมชื่อหมวด/ผู้ขาย จำนวนใบเสร็จ และคนกระทำ
     *
     * @param int $projectId รหัสโปรเจกต์
     * @return list<array<string, mixed>>
     */
    public static function listExpenses(int $projectId): array
    {
        $rows = DB::run(
            "SELECT e.id, e.title, e.amount, e.category_id, e.vendor_id, e.expense_date, e.state, e.note,
                    e.created_by, e.approval_by, e.approval_at, e.paid_by, e.paid_at, e.created_at,
                    c.name AS category_name, v.name AS vendor_name,
                    (SELECT COUNT(*) FROM project_expense_receipts r WHERE r.expense_id = e.id) AS receipt_count,
                    COALESCE(NULLIF(u1.display_name, ''), u1.username, 'ผู้ใช้ที่ลบแล้ว') AS created_by_name,
                    COALESCE(NULLIF(u2.display_name, ''), u2.username, 'ผู้ใช้ที่ลบแล้ว') AS approver_name,
                    COALESCE(NULLIF(u3.display_name, ''), u3.username, 'ผู้ใช้ที่ลบแล้ว') AS payer_name
             FROM project_expenses e
             LEFT JOIN project_budget_categories c ON c.id = e.category_id
             LEFT JOIN project_contacts v ON v.id = e.vendor_id
             LEFT JOIN users u1 ON u1.id = e.created_by
             LEFT JOIN users u2 ON u2.id = e.approval_by
             LEFT JOIN users u3 ON u3.id = e.paid_by
             WHERE e.project_id = ?
             ORDER BY e.created_at DESC, e.id DESC",
            [$projectId]
        )->fetchAll();

        return array_map(static fn(array $row): array => [
            'id' => (int)$row['id'],
            'title' => (string)$row['title'],
            'amount' => (string)$row['amount'],
            'category_id' => $row['category_id'] === null ? null : (int)$row['category_id'],
            'category_name' => $row['category_name'] === null ? null : (string)$row['category_name'],
            'vendor_id' => $row['vendor_id'] === null ? null : (int)$row['vendor_id'],
            'vendor_name' => $row['vendor_name'] === null ? null : (string)$row['vendor_name'],
            'expense_date' => $row['expense_date'] === null ? null : (string)$row['expense_date'],
            'state' => (string)$row['state'],
            'note' => $row['note'] === null ? null : (string)$row['note'],
            'created_by' => $row['created_by'] === null ? null : (int)$row['created_by'],
            'created_by_name' => $row['created_by_name'] === null ? null : (string)$row['created_by_name'],
            'approver_name' => $row['approver_name'] === null ? null : (string)$row['approver_name'],
            'payer_name' => $row['payer_name'] === null ? null : (string)$row['payer_name'],
            'receipt_count' => (int)$row['receipt_count'],
            'created_at' => (string)$row['created_at'],
        ], $rows);
    }

    /**
     * ค่าใช้จ่ายหนึ่งรายการของโปรเจกต์ (ไม่ตรวจสิทธิ์ ผู้เรียกตรวจเอง)
     *
     * @param int $projectId รหัสโปรเจกต์
     * @param int $id รหัสค่าใช้จ่าย
     * @return array<string, mixed>|null
     */
    public static function findExpense(int $projectId, int $id): ?array
    {
        return DB::run(
            'SELECT * FROM project_expenses WHERE id = ? AND project_id = ?',
            [$id, $projectId]
        )->fetch() ?: null;
    }

    /**
     * สร้างค่าใช้จ่ายร่าง (สมาชิกขึ้นไป)
     *
     * @param int $projectId รหัสโปรเจกต์
     * @param int $userId ผู้สร้าง
     * @param array<string, mixed> $input title, amount, category_id?, vendor_id?, expense_date?, note?
     * @return int รหัสค่าใช้จ่าย
     * @throws ProjectColumnException 422 เมื่อค่าใดผิดกฎ / 404 เมื่อหมวดหรือผู้ขายไม่พบ
     */
    public static function createExpense(int $projectId, int $userId, array $input): int
    {
        $data = self::checkedExpenseInput($input, $projectId, true);
        DB::run(
            'INSERT INTO project_expenses (project_id, title, amount, category_id, vendor_id, expense_date, note, created_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $projectId,
                $data['title'],
                $data['amount'],
                $data['category_id'],
                $data['vendor_id'],
                $data['expense_date'],
                $data['note'],
                $userId > 0 ? $userId : null,
            ]
        );
        return (int)DB::conn()->lastInsertId();
    }

    /**
     * แก้ค่าใช้จ่าย: ได้เฉพาะร่างและที่ไม่อนุมัติ (rejected) ตัวเลขเงินของขั้นอื่น
     * แก้ไม่ได้ตามหลักการเดียวกับเอกสาร (แตะเฉพาะหมายเหตุของขั้นที่ค้าง)
     *
     * @param int $projectId รหัสโปรเจกต์
     * @param int $id รหัสค่าใช้จ่าย
     * @param array<string, mixed> $input คีย์ที่ส่งมา
     * @throws ProjectColumnException 404 เมื่อไม่พบ / 422 เมื่อขั้นไม่ใช่ร่างหรือ rejected หรือค่าผิดกฎ
     */
    public static function updateExpense(int $projectId, int $id, array $input): void
    {
        $expense = self::findExpense($projectId, $id);
        if (!$expense) {
            throw new ProjectColumnException(404, 'ไม่พบค่าใช้จ่าย');
        }
        if (!in_array($expense['state'], ['draft', 'rejected'], true)) {
            throw new ProjectColumnException(422, 'ค่าใช้จ่ายที่ส่งขออนุมัติแล้วแก้ตัวเลขไม่ได้ ให้ยกเลิกแล้วสร้างรายการใหม่');
        }
        $data = self::checkedExpenseInput($input, $projectId, false);
        $sets = [];
        $params = [];
        foreach ($data as $key => $value) {
            $sets[] = "`$key` = ?";
            $params[] = $value;
        }
        $params[] = $id;
        DB::run(
            'UPDATE project_expenses SET ' . implode(', ', $sets) . ' WHERE id = ?',
            $params
        );
    }

    /**
     * ตรวจข้อมูลค่าใช้จ่าย: ชื่อ จำนวนเงิน หมวด ผู้ขาย วันที่ หมายเหตุ
     *
     * @param array<string, mixed> $input คีย์ที่ส่งมา
     * @param int $projectId รหัสโปรเจกต์
     * @param bool $isCreate true = สร้าง (ทุกช่องใช้ค่าเริ่มต้น)
     * @return array<string, mixed> ค่าที่ตรวจแล้ว
     * @throws ProjectColumnException 422 เมื่อค่าผิดกฎ / 404 เมื่อหมวดหรือผู้ขายไม่พบ
     */
    private static function checkedExpenseInput(array $input, int $projectId, bool $isCreate): array
    {
        $has = static fn(string $key): bool => array_key_exists($key, $input);
        $data = [];
        if ($isCreate || $has('title')) {
            $title = $has('title') && is_string($input['title']) ? trim(str_replace("\xC2\xA0", ' ', $input['title'])) : '';
            if ($title === '') {
                throw new ProjectColumnException(422, 'กรุณาระบุรายการค่าใช้จ่าย');
            }
            if (mb_strlen($title) > 255) {
                throw new ProjectColumnException(422, 'รายการค่าใช้จ่ายยาวได้ไม่เกิน 255 ตัวอักษร');
            }
            $data['title'] = $title;
        }
        if ($isCreate || $has('amount')) {
            $amount = $has('amount') ? $input['amount'] : null;
            if ($amount === null || $amount === '') {
                throw new ProjectColumnException(422, 'กรุณาระบุจำนวนเงิน');
            }
            $data['amount'] = ProjectCampaign::checkedMoney($amount, 'จำนวนเงิน');
        }
        if ($isCreate || $has('category_id')) {
            $categoryId = $input['category_id'] ?? null;
            if ($categoryId === null || $categoryId === '') {
                $data['category_id'] = null;
            } else {
                $exists = DB::run(
                    'SELECT id FROM project_budget_categories WHERE id = ? AND project_id = ?',
                    [(int)$categoryId, $projectId]
                )->fetchColumn();
                if (!$exists) {
                    throw new ProjectColumnException(404, 'ไม่พบหมวดงบ');
                }
                $data['category_id'] = (int)$categoryId;
            }
        }
        if ($isCreate || $has('vendor_id')) {
            $vendorId = $input['vendor_id'] ?? null;
            if ($vendorId === null || $vendorId === '') {
                $data['vendor_id'] = null;
            } else {
                $exists = DB::run(
                    'SELECT id FROM project_contacts WHERE id = ? AND project_id = ?',
                    [(int)$vendorId, $projectId]
                )->fetchColumn();
                if (!$exists) {
                    throw new ProjectColumnException(404, 'ไม่พบผู้ขายในสมุดรายชื่อ');
                }
                $data['vendor_id'] = (int)$vendorId;
            }
        }
        if ($isCreate || $has('expense_date')) {
            $date = $has('expense_date') && is_string($input['expense_date']) ? trim($input['expense_date']) : '';
            if ($date === '') {
                $data['expense_date'] = null;
            } else {
                $parsed = DateTime::createFromFormat('Y-m-d', $date);
                if (!$parsed || $parsed->format('Y-m-d') !== $date) {
                    throw new ProjectColumnException(422, 'วันที่ค่าใช้จ่ายไม่ถูกต้อง');
                }
                $data['expense_date'] = $date;
            }
        }
        if ($isCreate || $has('note')) {
            $note = $has('note') && is_string($input['note']) ? trim($input['note']) : '';
            if (mb_strlen($note) > 500) {
                throw new ProjectColumnException(422, 'หมายเหตุยาวได้ไม่เกิน 500 ตัวอักษร');
            }
            $data['note'] = $note === '' ? null : $note;
        }
        return $data;
    }

    /**
     * ตรวจสิทธิ์ผู้อนุมัติ: ผู้ดูแลขึ้นไป และถ้าอนุมัติของตัวเองต้องเป็นเจ้าของเท่านั้น
     * (REQ-F2: สมาชิกอนุมัติของตัวเองไม่ได้ เจ้าของอนุมัติของตัวเองได้ — ผู้ดูแล
     * ก็อนุมัติของตัวเองไม่ได้เหมือนกัน)
     *
     * @param array<string, mixed> $project โปรเจกต์ที่มี is_owner
     * @param int $userId ผู้จะอนุมัติ
     * @param int|null $createdBy ผู้สร้างค่าใช้จ่าย
     * @param string $action ชื่อการกระทำสำหรับข้อความผิดพลาด
     * @throws ProjectColumnException 403 เมื่อไม่มีสิทธิ์
     */
    public static function assertCanApprove(array $project, int $userId, ?int $createdBy, string $action): void
    {
        if ($userId <= 0) {
            throw new ProjectColumnException(403, 'ลิงก์แชร์' . $action . 'ไม่ได้');
        }
        $isAdmin = !empty($project['is_owner']) || ($project['user_role'] ?? '') === 'Admin';
        if (!$isAdmin) {
            throw new ProjectColumnException(403, 'คุณไม่มีสิทธิ์' . $action);
        }
        if ($createdBy !== null && $createdBy === $userId && empty($project['is_owner'])) {
            throw new ProjectColumnException(403, 'อนุมัติค่าใช้จ่ายของตัวเองไม่ได้ ให้เจ้าของโปรเจกต์เป็นผู้อนุมัติ');
        }
    }

    /**
     * เปลี่ยนขั้นของค่าใช้จ่าย พร้อมบันทึกว่าใครทำเมื่อไหร่ (REQ-F2)
     * ตรวจและเขียนภายใน lock ของโปรเจกต์ (กันสองคนกดพร้อมกัน last-write-wins)
     *
     * @param int $projectId รหัสโปรเจกต์
     * @param int $id รหัสค่าใช้จ่าย
     * @param string $toState ขั้นปลายทาง
     * @param int $userId ผู้ทำรายการ
     * @param array<string, mixed> $project โปรเจกต์ที่มี is_owner/user_role
     * @param bool $personalEntry true = ลงรายรับรายจ่ายส่วนตัวของผู้กดด้วย (REQ-F11)
     * @return array{state: string, finance_entry_id: int|null}
     * @throws ProjectColumnException 404/422 เมื่อขั้นไม่ถูกต้อง
     */
    public static function changeExpenseState(int $projectId, int $id, string $toState, int $userId, array $project, bool $personalEntry = false): array
    {
        if (!in_array($toState, self::EXPENSE_STATES, true)) {
            throw new ProjectColumnException(422, 'ขั้นของค่าใช้จ่ายไม่ถูกต้อง');
        }

        /** @var array{state: string, finance_entry_id: int|null} $result */
        $result = ProjectColumn::locked($projectId, static function () use ($projectId, $id, $toState, $userId, $project, $personalEntry): array {
            $expense = self::findExpense($projectId, $id);
            if (!$expense) {
                throw new ProjectColumnException(404, 'ไม่พบค่าใช้จ่าย');
            }
            $state = (string)$expense['state'];

            if ($toState === 'pending') {
                if ($state !== 'draft' && $state !== 'rejected') {
                    throw new ProjectColumnException(422, 'ค่าใช้จ่ายนี้ส่งขออนุมัติไปแล้ว');
                }
                DB::run('UPDATE project_expenses SET state = ? WHERE id = ?', ['pending', $id]);
            } elseif ($toState === 'approved' || $toState === 'rejected') {
                self::assertCanApprove($project, $userId, $expense['created_by'] === null ? null : (int)$expense['created_by'], 'อนุมัติค่าใช้จ่าย');
                if ($state !== 'pending') {
                    throw new ProjectColumnException(422, 'ค่าใช้จ่ายนี้ไม่ได้อยู่ระหว่างรออนุมัติ');
                }
                DB::run(
                    'UPDATE project_expenses SET state = ?, approval_by = ?, approval_at = CURRENT_TIMESTAMP WHERE id = ?',
                    [$toState, $userId > 0 ? $userId : null, $id]
                );
            } elseif ($toState === 'paid') {
                self::assertCanApprove($project, $userId, $expense['created_by'] === null ? null : (int)$expense['created_by'], 'บันทึกจ่ายแล้ว');
                if ($state !== 'approved') {
                    throw new ProjectColumnException(422, 'จ่ายได้เฉพาะค่าใช้จ่ายที่อนุมัติแล้ว');
                }
                DB::run(
                    'UPDATE project_expenses SET state = ?, paid_by = ?, paid_at = CURRENT_TIMESTAMP WHERE id = ?',
                    ['paid', $userId > 0 ? $userId : null, $id]
                );
            }

            $financeEntryId = null;
            if ($toState === 'paid' && $personalEntry && $userId > 0) {
                $financeEntryId = Finance::create($userId, [
                    'type' => 'expense',
                    'amount' => (string)$expense['amount'],
                    'category_id' => null,
                    'description' => 'ค่าใช้จ่ายโปรเจกต์ "' . $expense['title'] . '"',
                    'txn_date' => date('Y-m-d'),
                ]);
            }

            return ['state' => $toState, 'finance_entry_id' => $financeEntryId];
        });
        return $result;
    }

    /**
     * ลบค่าใช้จ่าย: ได้เฉพาะร่างและ rejected โดยผู้สร้างหรือผู้ดูแล
     * ขั้นอนุมัติ/จ่ายแล้วเป็นประวัติเงิน ลบไม่ได้
     *
     * @param int $projectId รหัสโปรเจกต์
     * @param int $id รหัสค่าใช้จ่าย
     * @param int $userId ผู้ลบ
     * @param bool $isAdmin ผู้ลบเป็นเจ้าของ/ผู้ดูแลหรือไม่
     * @throws ProjectColumnException 404/403/422
     */
    public static function deleteExpense(int $projectId, int $id, int $userId, bool $isAdmin): void
    {
        $expense = self::findExpense($projectId, $id);
        if (!$expense) {
            throw new ProjectColumnException(404, 'ไม่พบค่าใช้จ่าย');
        }
        if (!in_array($expense['state'], ['draft', 'rejected'], true)) {
            throw new ProjectColumnException(422, 'ค่าใช้จ่ายที่อนุมัติหรือจ่ายแล้วลบไม่ได้ เป็นประวัติเงินของโปรเจกต์');
        }
        // created_by เป็น NULL เมื่อผู้สร้างถูกลบไปแล้ว (FK SET NULL) — ไม่ใช่ของใคร ผู้ดูแลเท่านั้นลบได้
        if (!$isAdmin && ($expense['created_by'] === null || (int)$expense['created_by'] !== $userId)) {
            throw new ProjectColumnException(403, 'คุณไม่มีสิทธิ์ลบค่าใช้จ่ายนี้');
        }
        DB::run('DELETE FROM project_expenses WHERE id = ?', [$id]);
    }

    /* ── ใบเสร็จของค่าใช้จ่าย (REQ-F3) ── */

    /**
     * ใบเสร็จทั้งหมดของค่าใช้จ่ายหนึ่ง พร้อมชื่อไฟล์และคนแนบ
     *
     * @param int $expenseId รหัสค่าใช้จ่าย
     * @return list<array<string, mixed>>
     */
    public static function listReceipts(int $expenseId): array
    {
        $rows = DB::run(
            "SELECT r.file_id, f.name, f.mime_type, f.file_size, r.added_by, r.created_at,
                    COALESCE(NULLIF(u.display_name, ''), u.username, 'ผู้ใช้ที่ลบแล้ว') AS added_by_name
             FROM project_expense_receipts r
             JOIN files f ON f.id = r.file_id
             LEFT JOIN users u ON u.id = r.added_by
             WHERE r.expense_id = ?
             ORDER BY r.created_at ASC, r.file_id ASC",
            [$expenseId]
        )->fetchAll();

        return array_map(static fn(array $row): array => [
            'file_id' => (int)$row['file_id'],
            'name' => (string)$row['name'],
            'mime_type' => (string)$row['mime_type'],
            'file_size' => (int)$row['file_size'],
            'added_by' => $row['added_by'] === null ? null : (int)$row['added_by'],
            'added_by_name' => $row['added_by_name'] === null ? null : (string)$row['added_by_name'],
            'created_at' => (string)$row['created_at'],
        ], $rows);
    }

    /**
     * ผูกไฟล์ใบเสร็จกับค่าใช้จ่ายเมื่อยังมีที่ว่าง (นับใน lock ของโปรเจกต์)
     *
     * @return bool false เมื่อใบเสร็จครบ MAX_RECEIPTS
     */
    public static function linkReceiptIfRoom(int $projectId, int $expenseId, int $fileId, int $addedBy): bool
    {
        return ProjectColumn::locked($projectId, static function () use ($expenseId, $fileId, $addedBy): bool {
            if ((int)DB::run(
                'SELECT COUNT(*) FROM project_expense_receipts WHERE expense_id = ?',
                [$expenseId]
            )->fetchColumn() >= self::MAX_RECEIPTS) {
                return false;
            }
            DB::run(
                'INSERT IGNORE INTO project_expense_receipts (expense_id, file_id, added_by) VALUES (?, ?, ?)',
                [$expenseId, $fileId, $addedBy > 0 ? $addedBy : null]
            );
            return true;
        });
    }

    /**
     * ไฟล์ใบเสร็จที่ผูกกับค่าใช้จ่ายนี้จริง (ใช้ส่งเนื้อไฟล์)
     *
     * @param int $expenseId รหัสค่าใช้จ่าย
     * @param int $fileId รหัสไฟล์
     * @return array<string, mixed>|null แถว files
     */
    public static function findReceiptFile(int $expenseId, int $fileId): ?array
    {
        return DB::run(
            "SELECT f.* FROM project_expense_receipts r JOIN files f ON f.id = r.file_id
             WHERE r.expense_id = ? AND r.file_id = ? AND f.type = 'file'",
            [$expenseId, $fileId]
        )->fetch() ?: null;
    }

    /** ถอดใบเสร็จออกจากค่าใช้จ่าย (ตัวไฟล์ในคลังยังอยู่) */
    public static function unlinkReceipt(int $expenseId, int $fileId): void
    {
        DB::run('DELETE FROM project_expense_receipts WHERE expense_id = ? AND file_id = ?', [$expenseId, $fileId]);
    }

    /* ── สมุดรายชื่อลูกค้า/ผู้ขาย (REQ-F4) ── */

    /**
     * รายชื่อทั้งหมดของโปรเจกต์ ข้อมูลส่วนบุคคลเห็นเฉพาะคนในโปรเจกต์
     *
     * @param int $projectId รหัสโปรเจกต์
     * @return list<array<string, mixed>>
     */
    public static function listContacts(int $projectId): array
    {
        $rows = DB::run(
            'SELECT id, name, address, tax_id, branch, contact_name, phone, created_at
             FROM project_contacts WHERE project_id = ? ORDER BY name COLLATE utf8mb4_bin, id',
            [$projectId]
        )->fetchAll();

        return array_map(static fn(array $row): array => [
            'id' => (int)$row['id'],
            'name' => (string)$row['name'],
            'address' => $row['address'] === null ? null : (string)$row['address'],
            'tax_id' => $row['tax_id'] === null ? null : (string)$row['tax_id'],
            'branch' => $row['branch'] === null ? null : (string)$row['branch'],
            'contact_name' => $row['contact_name'] === null ? null : (string)$row['contact_name'],
            'phone' => $row['phone'] === null ? null : (string)$row['phone'],
            'created_at' => (string)$row['created_at'],
        ], $rows);
    }

    /**
     * ผู้ติดต่อหนึ่งรายการของโปรเจกต์ (ไม่ตรวจสิทธิ์ ผู้เรียกตรวจเอง)
     *
     * @param int $projectId รหัสโปรเจกต์
     * @param int $id รหัสรายชื่อ
     * @return array<string, mixed>|null
     */
    public static function findContact(int $projectId, int $id): ?array
    {
        return DB::run(
            'SELECT * FROM project_contacts WHERE id = ? AND project_id = ?',
            [$id, $projectId]
        )->fetch() ?: null;
    }

    /**
     * ตรวจข้อมูลรายชื่อ: ชื่อบังคับ เลขผู้เสียภาษี 13 หลัก (ถ้ากรอก)
     *
     * @param array<string, mixed> $input คีย์ที่ส่งมา
     * @param bool $isCreate true = สร้าง
     * @return array<string, mixed> ค่าที่ตรวจแล้ว
     * @throws ProjectColumnException 422 เมื่อค่าผิดกฎ
     */
    public static function checkedContactInput(array $input, bool $isCreate): array
    {
        $has = static fn(string $key): bool => array_key_exists($key, $input);
        $data = [];
        if ($isCreate || $has('name')) {
            $data['name'] = self::checkedName($input['name'] ?? null, 'ชื่อลูกค้า/ผู้ขาย');
        }
        foreach (['address' => 255, 'branch' => 60, 'contact_name' => 120, 'phone' => 40] as $key => $max) {
            if ($isCreate || $has($key)) {
                $value = $has($key) && is_string($input[$key]) ? trim($input[$key]) : '';
                if (mb_strlen($value) > $max) {
                    throw new ProjectColumnException(422, 'ข้อมูลรายชื่อยาวได้ไม่เกิน ' . $max . ' ตัวอักษร');
                }
                $data[$key] = $value === '' ? null : $value;
            }
        }
        if ($isCreate || $has('tax_id')) {
            $taxId = $has('tax_id') && is_string($input['tax_id']) ? preg_replace('/[\s\-]/', '', $input['tax_id']) ?? '' : '';
            if ($taxId !== '' && !preg_match('/^\d{13}$/', $taxId)) {
                throw new ProjectColumnException(422, 'เลขผู้เสียภาษีต้องเป็นตัวเลข 13 หลัก');
            }
            $data['tax_id'] = $taxId === '' ? null : $taxId;
        }
        return $data;
    }

    /**
     * เพิ่มรายชื่อ (สมาชิกขึ้นไป)
     *
     * @param int $projectId รหัสโปรเจกต์
     * @param array<string, mixed> $input ข้อมูลรายชื่อ
     * @return int รหัสรายชื่อ
     * @throws ProjectColumnException 422 เมื่อค่าผิดกฎ
     */
    public static function createContact(int $projectId, array $input): int
    {
        $data = self::checkedContactInput($input, true);
        $columns = ['project_id'];
        $placeholders = ['?'];
        $params = [$projectId];
        foreach ($data as $key => $value) {
            $columns[] = "`$key`";
            $placeholders[] = '?';
            $params[] = $value;
        }
        DB::run(
            'INSERT INTO project_contacts (' . implode(', ', $columns) . ') VALUES (' . implode(', ', $placeholders) . ')',
            $params
        );
        return (int)DB::conn()->lastInsertId();
    }

    /**
     * แก้รายชื่อ เขียนเฉพาะคีย์ที่ส่งมา
     *
     * @param int $projectId รหัสโปรเจกต์
     * @param int $id รหัสรายชื่อ
     * @param array<string, mixed> $input คีย์ที่ส่งมา
     * @throws ProjectColumnException 404/422
     */
    public static function updateContact(int $projectId, int $id, array $input): void
    {
        $data = self::checkedContactInput($input, false);
        ProjectColumn::locked($projectId, static function () use ($projectId, $id, $data): void {
            $exists = DB::run(
                'SELECT id FROM project_contacts WHERE id = ? AND project_id = ?',
                [$id, $projectId]
            )->fetchColumn();
            if (!$exists) {
                throw new ProjectColumnException(404, 'ไม่พบรายชื่อ');
            }
            $sets = [];
            $params = [];
            foreach ($data as $key => $value) {
                $sets[] = "`$key` = ?";
                $params[] = $value;
            }
            $params[] = $id;
            DB::run(
                'UPDATE project_contacts SET ' . implode(', ', $sets) . ' WHERE id = ?',
                $params
            );
        });
    }

    /**
     * ลบรายชื่อ เอกสารที่เคยเลือกรายชื่อนี้ยังอยู่แต่ไม่มีผู้ซื้อ/ผู้ขาย (ตาม FK)
     *
     * @param int $projectId รหัสโปรเจกต์
     * @param int $id รหัสรายชื่อ
     * @throws ProjectColumnException 404 เมื่อไม่พบ
     */
    public static function deleteContact(int $projectId, int $id): void
    {
        ProjectColumn::locked($projectId, static function () use ($projectId, $id): void {
            $exists = DB::run(
                'SELECT id FROM project_contacts WHERE id = ? AND project_id = ?',
                [$id, $projectId]
            )->fetchColumn();
            if (!$exists) {
                throw new ProjectColumnException(404, 'ไม่พบรายชื่อ');
            }
            DB::run('DELETE FROM project_contacts WHERE id = ?', [$id]);
        });
    }
}
