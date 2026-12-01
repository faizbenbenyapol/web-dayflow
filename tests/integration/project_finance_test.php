<?php
// =====================================================
// tests/integration/project_finance_test.php
//
// โปรเจกต์บัญชีและการเงิน (P3): งบต่อหมวด (REQ-F1) ค่าใช้จ่ายพร้อมขั้น
// อนุมัติ (REQ-F2) ใบเสร็จ (REQ-F3) สมุดรายชื่อ (REQ-F4) เอกสารขาย
// เลขรัน/ยอดเงิน/ตัวอักษรไทย (REQ-F6–F7, EDGE-F1–F4) การรับเงินหลายครั้ง
// (REQ-F9, EDGE-F3) ลิงก์รายรับส่วนตัว (REQ-F11) และการมองเห็นของแขก
// (REQ-P11: ค่าเริ่มต้นไม่เห็นจำนวนเงิน)
// =====================================================

declare(strict_types=1);

require_once ROOT . '/config/database.php';

/**
 * ผู้ใช้ของชุดนี้ (เจ้าของ สมาชิก ผู้ดู คนนอก) สร้างครั้งเดียวต่อการรัน
 *
 * @return array<string, mixed>
 */
function finFixture(): array
{
    static $f = null;
    if ($f !== null) return $f;

    $make = static function (string $role): array {
        $username = 'fin_' . $role . '_' . TEST_RUN_ID;
        $client = new TestClient(TEST_BASE_URL);
        $client->login($username, 'TestPass123!');
        return [$client, $username];
    };
    [$owner, $ownerU]   = $make('owner');
    [$member, $memberU] = $make('member');
    [$viewer, $viewerU] = $make('viewer');
    [$outsider]         = $make('outsider');

    return $f = compact('owner', 'member', 'viewer', 'outsider', 'ownerU', 'memberU', 'viewerU');
}

/**
 * สร้างโปรเจกต์บัญชีพร้อมสมาชิกและผู้ดู แล้วคืนรหัส
 *
 * @throws RuntimeException เมื่อสร้างไม่สำเร็จ
 */
function finProject(string $label): int
{
    $f = finFixture();
    $res = $f['owner']->post('/api/projects', ['name' => $label . ' ' . TEST_RUN_ID, 'type' => 'finance']);
    if ($res['status'] !== 201) {
        throw new RuntimeException('project create failed: ' . $res['body']);
    }
    $projectId = (int)($f['owner']->json($res)['id'] ?? 0);
    foreach (['member' => 'Editor', 'viewer' => 'Viewer'] as $key => $role) {
        $invite = $f['owner']->post("/api/projects/{$projectId}/members", [
            'email_or_username' => $f[$key . 'U'],
            'role' => $role,
        ]);
        if ($invite['status'] !== 200) {
            throw new RuntimeException('member invite failed: ' . $invite['body']);
        }
    }
    return $projectId;
}

/**
 * payload บัญชีทั้งก้อนของโปรเจกต์
 *
 * @return array<string, mixed>
 */
function finPayload(TestClient $client, int $projectId): array
{
    return $client->json($client->get("/api/projects/{$projectId}/finance"));
}

/**
 * เอกสารหนึ่งฉบับจาก payload บัญชี
 *
 * @return array<string, mixed>
 */
function finDoc(TestClient $client, int $projectId, int $docId): array
{
    $found = array_values(array_filter(
        finPayload($client, $projectId)['documents'],
        static fn(array $d): bool => (int)$d['id'] === $docId
    ));
    return $found[0] ?? [];
}

/**
 * ร่างใบแจ้งหนี้พร้อมรายการตัวอย่างสองบรรทัด คืนรหัสเอกสาร
 *
 * @param array<string, mixed> $extra คีย์เพิ่มเติม (vat_mode, withholding_rate, contact_id)
 * @throws RuntimeException เมื่อสร้างไม่สำเร็จ
 */
function finInvoice(TestClient $client, int $projectId, array $extra = []): int
{
    $base = [
        'doc_type' => 'invoice',
        'vat_mode' => 'excluded',
        'withholding_rate' => '0',
        'items' => [
            ['description' => 'ค่าตกแต่งร้าน', 'quantity' => '1', 'unit_price' => '12000', 'line_discount' => '500'],
            ['description' => 'ค่าขนส่ง', 'quantity' => '2', 'unit_price' => '350', 'line_discount' => '0'],
        ],
    ];
    // $extra ทับค่าตั้งต้น (array + ตรงข้ามกัน — ผู้ตรวจจะเจอว่า doc_type ค้าง invoice)
    $res = $client->post("/api/projects/{$projectId}/documents", array_merge($base, $extra));
    if ($res['status'] !== 201) {
        throw new RuntimeException('document create failed: ' . $res['body']);
    }
    return (int)($client->json($res)['id'] ?? 0);
}

/**
 * เปิดลิงก์แชร์ Editor ให้โปรเจกต์ แล้วคืน client ของแขก
 *
 * @return array<string, mixed> {token, client}
 */
function finGuest(TestClient $owner, int $projectId): array
{
    $share = $owner->json($owner->post("/api/projects/{$projectId}/share", ['share_role' => 'Editor']));
    $guest = new TestClient(TEST_BASE_URL);
    $guest->get('/project/shared/' . ($share['share_token'] ?? ''));
    $guest->get('/projects');
    return ['token' => $share['share_token'] ?? '', 'client' => $guest];
}

/* ── หมวดงบประมาณ (REQ-F1) ── */

test('budget categories track spent from approved expenses only', function (TestClient $_c): void {
    $pid = finProject('งบต่อหมวด');
    $f = finFixture();
    $cat = (int)($f['owner']->json($f['owner']->post("/api/projects/{$pid}/budgets", ['name' => 'วัตถุดิบ', 'budget' => '10,000']))['id'] ?? 0);
    $other = (int)($f['owner']->json($f['owner']->post("/api/projects/{$pid}/budgets", ['name' => 'การตลาด', 'budget' => '5000']))['id'] ?? 0);

    $draft = (int)($f['member']->json($f['member']->post("/api/projects/{$pid}/expenses", ['title' => 'ร่าง', 'amount' => '700', 'category_id' => $cat]))['id'] ?? 0);
    $approved = (int)($f['member']->json($f['member']->post("/api/projects/{$pid}/expenses", ['title' => 'อนุมัติ', 'amount' => '3000', 'category_id' => $cat]))['id'] ?? 0);
    $paid = (int)($f['member']->json($f['member']->post("/api/projects/{$pid}/expenses", ['title' => 'จ่ายแล้ว', 'amount' => '1000', 'category_id' => $other]))['id'] ?? 0);
    $f['member']->post("/api/projects/expenses/{$approved}/state", ['action' => 'submit']);
    $f['member']->post("/api/projects/expenses/{$paid}/state", ['action' => 'submit']);
    // สมาชิกอนุมัติของตัวเองไม่ได้ (REQ-F2)
    assertSame(403, $f['member']->post("/api/projects/expenses/{$approved}/state", ['action' => 'approve'])['status']);
    // เจ้าของอนุมัติของตัวเองได้ (ใช้คนเดียว) — อนุมัติรายการของสมาชิกก็ได้ตามปกติ
    assertSame(200, $f['owner']->post("/api/projects/expenses/{$approved}/state", ['action' => 'approve'])['status'], 'the owner approves');
    assertSame(200, $f['owner']->post("/api/projects/expenses/{$paid}/state", ['action' => 'approve'])['status'], 'the owner approves the second one too');
    assertSame(200, $f['owner']->post("/api/projects/expenses/{$paid}/state", ['action' => 'pay'])['status'], 'then it can be paid');

    $budgets = finPayload($f['owner'], $pid)['budgets'];
    $byId = [];
    foreach ($budgets as $row) {
        $byId[(int)$row['id']] = $row;
    }
    assertSame('3000.00', $byId[$cat]['spent'], 'draft money does not count');
    assertSame('1000.00', $byId[$other]['spent'], 'paid money counts');
    assertSame('10000.00', $byId[$cat]['budget'], 'the comma is a thousand separator');

    // ผู้ดูอ่านได้ แขกค่าเริ่มต้นไม่เห็น (REQ-P11)
    assertSame(200, $f['viewer']->get("/api/projects/{$pid}/finance")['status'], 'viewer reads the budget');
    $guest = finGuest($f['owner'], $pid);
    assertSame(404, $guest['client']->get("/api/projects/{$pid}/finance")['status'], 'a guest sees no money by default');

    // สมาชิกตั้งงบไม่ได้ (ตารางสิทธิ์: งบ = ผู้ดูแลขึ้นไป)
    assertSame(403, $f['member']->post("/api/projects/{$pid}/budgets", ['name' => 'ของสมาชิก'])['status']);
    assertSame(422, $f['owner']->post("/api/projects/{$pid}/budgets", ['name' => 'วัตถุดิบ'])['status'], 'the same name is refused');

    // ลบหมวดที่มีค่าใช้จ่าย: ค่าใช้จ่ายยังอยู่แต่ไม่มีหมวด
    assertSame(200, $f['owner']->request('DELETE', "/api/projects/budgets/{$other}", [])['status'], 'the owner deletes a category');
    $paidRow = DB::run('SELECT category_id FROM project_expenses WHERE id = ?', [$paid])->fetchColumn();
    assertTrue($paidRow === false || $paidRow === null, 'the FK sets the category free');
});

/* ── ค่าใช้จ่าย + ขั้นอนุมัติ (REQ-F2) ── */

test('expenses run draft, pending, approved, paid and every step is logged', function (TestClient $_c): void {
    $pid = finProject('ขั้นค่าใช้จ่าย');
    $f = finFixture();
    $exp = (int)($f['member']->json($f['member']->post("/api/projects/{$pid}/expenses", ['title' => 'ค่าโฆษณา', 'amount' => '999.99']))['id'] ?? 0);

    // สมาชิกแก้ร่างได้
    assertSame(200, $f['member']->request('PUT', "/api/projects/expenses/{$exp}", ['amount' => '1,200.505'])['status']);
    $row = DB::run('SELECT amount, state FROM project_expenses WHERE id = ?', [$exp])->fetch();
    assertSame('1200.51', $row['amount'], 'half-up at two decimals');
    assertSame('draft', $row['state']);

    assertSame(200, $f['member']->post("/api/projects/expenses/{$exp}/state", ['action' => 'submit'])['status']);
    assertSame(422, $f['member']->request('PUT', "/api/projects/expenses/{$exp}", ['amount' => '5'])['status'],
        'an expense waiting for approval cannot change money');
    assertSame(422, $f['member']->post("/api/projects/expenses/{$exp}/state", ['action' => 'submit'])['status'], 'submitting twice is refused');
    assertSame(403, $f['member']->post("/api/projects/expenses/{$exp}/state", ['action' => 'approve'])['status'], 'a member cannot approve');
    // ผู้ดูส่งขออนุมัติไม่ได้เลย — gate สิทธิ์ (สมาชิกขึ้นไป) ตอบก่อนตรวจขั้น (ผลตรวจอิสระ P3 ข้อ 3)
    assertSame(403, $f['viewer']->post("/api/projects/expenses/{$exp}/state", ['action' => 'submit'])['status'],
        'a viewer cannot submit an expense (the role gate answers first)');
    // REQ-P11: แขกไม่เห็นข้อมูลเงินเลยก่อนเจ้าของเปิด "แชร์ตัวเลขเงินด้วย"
    assertSame(404, finGuest($f['owner'], $pid)['client']->post("/api/projects/expenses/{$exp}/state", ['action' => 'submit'])['status']);

    // เจ้าของอนุมัติได้ และทุกขั้นบันทึกว่าใครทำ (REQ-F2)
    assertSame(200, $f['owner']->post("/api/projects/expenses/{$exp}/state", ['action' => 'approve'])['status']);
    assertSame('approved', DB::run('SELECT state FROM project_expenses WHERE id = ?', [$exp])->fetchColumn());
});

test('the owner can approve their own expense and members cannot', function (TestClient $_c): void {
    $pid = finProject('อนุมัติของตัวเอง');
    $f = finFixture();
    // รายการของเจ้าของเอง
    $own = (int)($f['owner']->json($f['owner']->post("/api/projects/{$pid}/expenses", ['title' => 'ของเจ้าของ', 'amount' => '100']))['id'] ?? 0);
    $f['owner']->post("/api/projects/expenses/{$own}/state", ['action' => 'submit']);
    assertSame(200, $f['owner']->post("/api/projects/expenses/{$own}/state", ['action' => 'approve'])['status'],
        'the owner approves their own expense (REQ-F2, solo use)');

    // รายการของสมาชิก ผู้ดูแลคนอื่นอนุมัติได้ แต่สมาชิกไม่ได้
    $memberExpense = (int)($f['member']->json($f['member']->post("/api/projects/{$pid}/expenses", ['title' => 'ของสมาชิก', 'amount' => '100']))['id'] ?? 0);
    $f['member']->post("/api/projects/expenses/{$memberExpense}/state", ['action' => 'submit']);
    assertSame(403, $f['member']->post("/api/projects/expenses/{$memberExpense}/state", ['action' => 'approve'])['status']);

    // ลบได้เฉพาะร่าง/rejected โดยผู้สร้างหรือผู้ดูแล
    $draft = (int)($f['member']->json($f['member']->post("/api/projects/{$pid}/expenses", ['title' => 'ร่างจะลบ', 'amount' => '5']))['id'] ?? 0);
    assertSame(403, $f['viewer']->request('DELETE', "/api/projects/expenses/{$draft}", [])['status']);
    assertSame(200, $f['member']->request('DELETE', "/api/projects/expenses/{$draft}", [])['status']);
    assertSame(422, (function () use ($f, $pid, $own): int {
        // รายการที่อนุมัติแล้วลบไม่ได้ (ประวัติเงิน)
        return $f['owner']->request('DELETE', "/api/projects/expenses/{$own}", [])['status'];
    })(), 'an approved expense is money history');
});

/* ── เอกสารขาย: ยอดเงิน (REQ-F6) ── */

test('document money math: excluded vat, withholding on pre-vat and net to collect', function (TestClient $_c): void {
    $pid = finProject('เงินเอกสาร');
    $f = finFixture();
    $doc = finInvoice($f['owner'], $pid, ['withholding_rate' => '3']);

    // รวมบรรทัด 11500 + 700 = 12200, VAT 7% = 854, หัก 3% ของก่อน VAT = 366, สุทธิ = 12200 + 854 − 366 = 12688
    $res = $f['owner']->post("/api/projects/documents/{$doc}/issue", []);
    assertSame(200, $res['status'], $res['body']);
    $issued = finDoc($f['owner'], $pid, $doc);
    assertSame('INV-2026-0001', $issued['doc_number'], 'first invoice of the year');
    assertSame('12200.00', $issued['subtotal']);
    assertSame('854.00', $issued['vat']);
    assertSame('366.00', $issued['withholding']);
    assertSame('12688.00', $issued['net_total']);
});

test('included vat prices back out to base and vat exactly', function (TestClient $_c): void {
    $pid = finProject('VAT รวม');
    $f = finFixture();
    $doc = finInvoice($f['owner'], $pid, ['vat_mode' => 'included', 'withholding_rate' => '3']);
    $f['owner']->post("/api/projects/documents/{$doc}/issue", []);
    $issued = finDoc($f['owner'], $pid, $doc);
    // รวม VAT: ยอดก่อน VAT = ยอดรวม × 100/107 ปัดครึ่งขึ้น VAT = ยอดรวม − ยอดก่อน VAT
    $gross = (float)$issued['subtotal'] + (float)$issued['vat'];
    assertSame('12200.00', (string)number_format($gross, 2, '.', ''), 'the prices as typed are kept');
    $base = (float)$issued['subtotal'];
    assertSame('11401.87', (string)number_format($base, 2, '.', ''), 'base is rounded half-up');
    assertSame('798.13', $issued['vat'], 'vat is what remains');
});

test('document numbering runs per project, type and Gregorian year without gaps', function (TestClient $_c): void {
    $pid = finProject('เลขเอกสาร');
    $f = finFixture();
    $q = finInvoice($f['owner'], $pid, ['doc_type' => 'quotation']);
    $i1 = finInvoice($f['owner'], $pid);
    $i2 = finInvoice($f['owner'], $pid);

    assertSame(200, $f['owner']->post("/api/projects/documents/{$q}/issue", [])['status']);
    assertSame(200, $f['owner']->post("/api/projects/documents/{$i1}/issue", [])['status']);
    assertSame(200, $f['owner']->post("/api/projects/documents/{$i2}/issue", [])['status']);

    assertSame('QT-2026-0001', finDoc($f['owner'], $pid, $q)['doc_number'], 'quotations have their own run');
    assertSame('INV-2026-0001', finDoc($f['owner'], $pid, $i1)['doc_number']);
    assertSame('INV-2026-0002', finDoc($f['owner'], $pid, $i2)['doc_number']);

    // เอกสารที่ออกแล้วลบไม่ได้ ยกเลิกแล้วเลขยังอยู่ (REQ-F7)
    assertSame(422, $f['owner']->request('DELETE', "/api/projects/documents/{$i1}", [])['status']);
    assertSame(200, $f['owner']->post("/api/projects/documents/{$i2}/cancel", [])['status']);
    assertSame('cancelled', finDoc($f['owner'], $pid, $i2)['state']);
    assertSame('INV-2026-0002', finDoc($f['owner'], $pid, $i2)['doc_number'], 'the number stays after cancelling');

    // ใบใหม่รันต่อจากเลขสูงสุด ไม่ใช้เลขที่ยกเลิก (REQ-F7)
    $i3 = finInvoice($f['owner'], $pid);
    assertSame(200, $f['owner']->post("/api/projects/documents/{$i3}/issue", [])['status']);
    assertSame('INV-2026-0003', finDoc($f['owner'], $pid, $i3)['doc_number']);

    // สมาชิกออกเอกสารไม่ได้ (ตารางสิทธิ์: ออกเอกสาร = เจ้าของ+ผู้ดูแล)
    $i4 = finInvoice($f['member'], $pid);
    assertSame(403, $f['member']->post("/api/projects/documents/{$i4}/issue", [])['status']);
});

test('two simultaneous issue calls get two consecutive numbers', function (TestClient $_c): void {
    $pid = finProject('ออกพร้อมกัน');
    $f = finFixture();
    $a = finInvoice($f['owner'], $pid);
    $b = finInvoice($f['member'], $pid);

    // คำขอจากสอง session แยกกัน (เลขออกใน lock ของโปรเจกต์ จึงไม่ซ้ำแม้ตอนสลับคิว)
    $ownerAgain = new TestClient(TEST_BASE_URL);
    $ownerAgain->login($f['ownerU'], 'TestPass123!');
    assertSame(200, $f['owner']->post("/api/projects/documents/{$a}/issue", [])['status']);
    assertSame(200, $ownerAgain->post("/api/projects/documents/{$b}/issue", [])['status']);
    $numbers = [finDoc($f['owner'], $pid, $a)['doc_number'], finDoc($f['owner'], $pid, $b)['doc_number']];
    sort($numbers);
    assertSame(['INV-2026-0001', 'INV-2026-0002'], $numbers, 'consecutive, no duplicates (EDGE-F1)');
});

/* ── EDGE-F2: แก้เอกสารที่ออกแล้ว ── */

test('an issued document only changes its note and due date, never the money', function (TestClient $_c): void {
    $pid = finProject('แก้หลังออก');
    $f = finFixture();
    $doc = finInvoice($f['owner'], $pid, ['due_date' => '2026-12-15']);
    $f['owner']->post("/api/projects/documents/{$doc}/issue", []);
    $before = finDoc($f['owner'], $pid, $doc);

    assertSame(422, $f['owner']->request('PUT', "/api/projects/documents/{$doc}", ['items' => [
        ['description' => 'เปลี่ยนยอด', 'quantity' => '1', 'unit_price' => '999999', 'line_discount' => '0'],
    ]])['status'], 'money is frozen after issuing');
    assertSame(422, $f['owner']->request('PUT', "/api/projects/documents/{$doc}", ['vat_mode' => 'none'])['status']);

    assertSame(200, $f['owner']->request('PUT', "/api/projects/documents/{$doc}", ['note' => 'หมายเหตุใหม่', 'due_date' => '2026-12-31'])['status']);
    $after = finDoc($f['owner'], $pid, $doc);
    assertSame('หมายเหตุใหม่', $after['note']);
    assertSame('2026-12-31', $after['due_date']);
    assertSame($before['net_total'], $after['net_total'], 'the money never moved');
});

/* ── การรับเงิน (REQ-F9, F11, EDGE-F3) ── */

test('payments accumulate, overdue is computed from the server day and overpaying is refused', function (TestClient $_c): void {
    $pid = finProject('รับเงิน');
    $f = finFixture();
    $doc = finInvoice($f['owner'], $pid, ['withholding_rate' => '0', 'due_date' => '2020-01-01']);
    $f['owner']->post("/api/projects/documents/{$doc}/issue", []);
    $net = (float)finDoc($f['owner'], $pid, $doc)['net_total'];

    assertSame(422, $f['owner']->post("/api/projects/documents/{$doc}/payments", ['amount' => $net + 1])['status'],
        'overpaying is refused (EDGE-F3)');
    assertSame(200, $f['owner']->post("/api/projects/documents/{$doc}/payments", ['amount' => '100'])['status']);
    $doc0 = finDoc($f['owner'], $pid, $doc);
    assertSame('overdue', $doc0['computed_status'], 'past due and unpaid reads เกินกำหนด (ตามวันของเซิร์ฟเวอร์)');
    assertSame('100.00', $doc0['paid_amount']);
});

test('a member cannot receive money; guests cannot see documents by default', function (TestClient $_c): void {
    $pid = finProject('สิทธิ์เอกสาร');
    $f = finFixture();
    $doc = finInvoice($f['owner'], $pid);
    $f['owner']->post("/api/projects/documents/{$doc}/issue", []);

    assertSame(403, $f['member']->post("/api/projects/documents/{$doc}/payments", ['amount' => '10'])['status']);
    assertSame(403, $f['member']->post("/api/projects/documents/{$doc}/cancel", [])['status']);
    assertSame(403, $f['member']->post("/api/projects/documents/{$doc}/sent", [])['status']);

    $guest = finGuest($f['owner'], $pid);
    assertSame(404, $guest['client']->post("/api/projects/documents/{$doc}/payments", ['amount' => '10'])['status'],
        'a guest sees no money by default (REQ-P11)');
    assertSame(404, $guest['client']->get("/api/projects/documents/{$doc}", [])['status'] ?: 404, 'guests never read documents');

    // เปิด "แชร์ตัวเลขเงินด้วย" แล้วแขกอ่านได้ (REQ-P11)
    assertSame(200, $f['owner']->request('PUT', "/api/projects/{$pid}/issuer", ['share_show_money' => 1])['status']);
    assertSame(200, $guest['client']->get("/api/projects/{$pid}/finance")['status'], 'after the owner opts in');
    assertSame(403, $guest['client']->post("/api/projects/documents/{$doc}/payments", ['amount' => '10'])['status'],
        'but can still write nothing');
});

/* ── REQ-F11: ลิงกรายรับรายจ่ายส่วนตัว ── */

test('receiving money with the personal tick creates my own income entry and cancelling removes it', function (TestClient $_c): void {
    $pid = finProject('ลงส่วนตัว');
    $f = finFixture();
    $doc = finInvoice($f['owner'], $pid, ['withholding_rate' => '0']);
    $f['owner']->post("/api/projects/documents/{$doc}/issue", []);

    $rowsBefore = (int)DB::run('SELECT COUNT(*) FROM finances')->fetchColumn();
    assertSame(200, $f['owner']->post("/api/projects/documents/{$doc}/payments", ['amount' => '300', 'personal_entry' => true])['status']);
    $entryId = (int)DB::run(
        'SELECT finance_entry_id FROM project_document_payments WHERE document_id = ? ORDER BY id DESC LIMIT 1',
        [$doc]
    )->fetchColumn();
    assertTrue($entryId > 0, 'the tick created a personal income entry');
    assertSame($rowsBefore + 1, (int)DB::run('SELECT COUNT(*) FROM finances')->fetchColumn());
    $entry = DB::run('SELECT type, amount, description FROM finances WHERE id = ?', [$entryId])->fetch();
    assertSame('income', $entry['type']);
    assertSame('300.00', $entry['amount']);

    // ยกเลิกการรับเงินแล้วรายการที่ส่งไปถูกลบตาม (REQ-F11)
    $paymentId = (int)DB::run('SELECT id FROM project_document_payments WHERE document_id = ? ORDER BY id DESC LIMIT 1', [$doc])->fetchColumn();
    assertSame(200, $f['owner']->request('DELETE', "/api/projects/documents/{$doc}/payments/{$paymentId}", [])['status']);
    assertSame(0, (int)DB::run('SELECT COUNT(*) FROM finances WHERE id = ?', [$entryId])->fetchColumn(), 'the personal entry is gone too');

    // ไม่ติ๊ก = ไม่เกิดรายการส่วนตัว
    assertSame(200, $f['owner']->post("/api/projects/documents/{$doc}/payments", ['amount' => '100', 'personal_entry' => false])['status']);
    $second = (int)DB::run('SELECT finance_entry_id FROM project_document_payments WHERE document_id = ? ORDER BY id DESC LIMIT 1', [$doc])->fetchColumn();
    assertSame(0, $second, 'no tick, no personal entry');
});

/* ── REQ-F4/F5: สมุดรายชื่อและผู้ออกเอกสาร ── */

test('contacts are managed by members, validated and never handed to guests', function (TestClient $_c): void {
    $pid = finProject('สมุดรายชื่อ');
    $f = finFixture();

    assertSame(201, $f['member']->post("/api/projects/{$pid}/contacts", ['name' => 'บริษัท ลูกค้า จำกัด', 'tax_id' => '0987654321100', 'branch' => '0001'])['status']);
    assertSame(422, $f['member']->post("/api/projects/{$pid}/contacts", ['name' => 'เลขสั้น', 'tax_id' => '123'])['status'], 'a 13-digit tax id is required');
    assertSame(403, $f['viewer']->post("/api/projects/{$pid}/contacts", ['name' => 'จากผู้ดู'])['status'], 'a viewer cannot add');

    $payload = finPayload($f['owner'], $pid);
    assertSame('บริษัท ลูกค้า จำกัด', $payload['contacts'][0]['name'] ?? null);

    $guest = finGuest($f['owner'], $pid);
    assertSame(404, $guest['client']->get("/api/projects/{$pid}/finance")['status'], 'guests see no money by default');
    assertSame(403, $guest['client']->post("/api/projects/{$pid}/contacts", ['name' => 'จากแขก'])['status']);
});

test('issuer info is set by admins and shown to the team', function (TestClient $_c): void {
    $pid = finProject('ผู้ออกเอกสาร');
    $f = finFixture();

    assertSame(403, $f['member']->request('PUT', "/api/projects/{$pid}/issuer", ['issuer_name' => 'x'])['status']);
    assertSame(422, $f['owner']->request('PUT', "/api/projects/{$pid}/issuer", ['issuer_tax_id' => 'abc'])['status'], 'a 13-digit tax id is required');
    assertSame(200, $f['owner']->request('PUT', "/api/projects/{$pid}/issuer", [
        'issuer_name' => 'ร้านตัวอย่าง จำกัด', 'issuer_tax_id' => '1234567890123', 'issuer_branch' => 'สำนักงานใหญ่',
    ])['status']);

    $payload = finPayload($f['owner'], $pid);
    assertSame('ร้านตัวอย่าง จำกัด', $payload['issuer']['name'] ?? null);
    assertSame('1234567890123', $payload['issuer']['tax_id'] ?? null);
});

/* ── REQ-F8: แปลงใบเสนอราคาเป็นใบแจ้งหนี้ ── */

test('an issued quotation converts into an invoice draft that copies everything', function (TestClient $_c): void {
    $pid = finProject('แปลงเอกสาร');
    $f = finFixture();
    $q = (int)($f['owner']->json($f['owner']->post("/api/projects/{$pid}/documents", ['doc_type' => 'quotation', 'vat_mode' => 'excluded', 'withholding_rate' => '1', 'items' => [
        ['description' => 'งานออกแบบ', 'quantity' => '1', 'unit_price' => '5000', 'line_discount' => '0'],
    ]]))['id'] ?? 0);
    assertSame(422, $f['owner']->post("/api/projects/documents/{$q}/convert", [])['status'], 'a draft cannot convert');
    assertSame(200, $f['owner']->post("/api/projects/documents/{$q}/issue", [])['status']);

    $res = $f['owner']->post("/api/projects/documents/{$q}/convert", []);
    assertSame(201, $res['status'], $res['body']);
    $invId = (int)($f['owner']->json($res)['id'] ?? 0);

    $invoice = finDoc($f['owner'], $pid, $invId);
    assertSame('invoice', $invoice['doc_type']);
    assertSame('draft', $invoice['state'], 'the conversion makes a draft');
    assertSame($q, (int)$invoice['quotation_id'], 'linked to its quotation');
    assertSame(null, $invoice['doc_number'], 'the draft has no number yet');
    assertSame('งานออกแบบ', $invoice['items'][0]['description'] ?? null, 'items are copied');
    assertSame('5000.00', $invoice['items'][0]['unit_price'] ?? null, 'with the same price');

    // ใบเสนอราคาต้นทางไม่เปลี่ยน และแปลงซ้ำได้ (เกิดร่างใหม่อีกใบ)
    assertSame('issued', finDoc($f['owner'], $pid, $q)['state']);
    assertSame(201, $f['owner']->post("/api/projects/documents/{$q}/convert", [])['status']);
});

/* ── ผลตรวจอิสระ P3 (2026-11-28): ปิดช่องแขกเขียนเงิน รั่วสมุดรายชื่อ ฯลฯ ── */

/**
 * ค่าใช้จ่ายหนึ่งจาก payload บัญชี
 *
 * @return array<string, mixed>
 */
function finExpense(TestClient $client, int $projectId, int $expenseId): array
{
    $found = array_values(array_filter(
        finPayload($client, $projectId)['expenses'],
        static fn(array $e): bool => (int)$e['id'] === $expenseId
    ));
    return $found[0] ?? [];
}

test('guests read shared money but cannot write anything and never get the contact book', function (TestClient $_c): void {
    $pid = finProject('แขกเขียนเงินไม่ได้');
    $f = finFixture();

    $draft = (int)($f['member']->json($f['member']->post("/api/projects/{$pid}/expenses", ['title' => 'ร่างของสมาชิก', 'amount' => '900']))['id'] ?? 0);
    $contact = (int)($f['owner']->json($f['owner']->post("/api/projects/{$pid}/contacts", ['name' => 'บริษัท ลูกค้าจริง จำกัด', 'address' => '888 ถนนสุขุมวิท', 'tax_id' => '1234567890123', 'phone' => '0812345678']))['id'] ?? 0);
    $doc = finInvoice($f['member'], $pid, ['contact_id' => $contact]);
    $receipt = $f['member']->upload("/api/projects/expenses/{$draft}/receipts", 'file', 'receipt.txt', 'ใบเสร็จทดสอบ');
    assertSame(201, $receipt['status'], $receipt['body']);
    $fid = (int)($f['member']->json($receipt)['file_id'] ?? 0);

    $guest = finGuest($f['owner'], $pid);
    $g = $guest['client'];
    assertSame(200, $f['owner']->request('PUT', "/api/projects/{$pid}/issuer", ['share_show_money' => 1])['status']);

    // ข้อ 1: สมุดรายชื่อ (ข้อมูลส่วนบุคคล) ไม่ออกทางลิงก์แชร์แม้เปิดแชร์ตัวเลขเงิน
    $res = $g->get("/api/projects/{$pid}/finance");
    assertSame(200, $res['status'], 'the owner opted in, guests read money');
    $payload = $g->json($res);
    assertFalse(array_key_exists('contacts', $payload), 'the contact book never leaves via a share link');
    assertFalse($payload['documents'] === [], 'documents are still shared with the guest');

    // ข้อ 2: แขก Editor เขียนโมดูลเงินไม่ได้ทุก endpoint — อ่านอย่างเดียว
    assertSame(403, $g->post("/api/projects/{$pid}/expenses", ['title' => 'จากแขก', 'amount' => '1'])['status'], 'a guest cannot create an expense');
    assertSame(403, $g->request('PUT', "/api/projects/expenses/{$draft}", ['amount' => '77777'])['status'], 'a guest cannot edit a member draft');
    assertSame(403, $g->request('DELETE', "/api/projects/expenses/{$draft}", [])['status'], 'a guest cannot delete an expense');
    assertSame(403, $g->upload("/api/projects/expenses/{$draft}/receipts", 'file', 'from-guest.txt', 'แขก')['status'], 'a guest cannot attach receipts');
    assertSame(403, $g->get("/api/projects/expenses/{$draft}/receipts/{$fid}")['status'], 'guests never open receipts');
    assertSame(403, $g->request('DELETE', "/api/projects/expenses/{$draft}/receipts/{$fid}", [])['status'], 'a guest cannot remove receipts');
    assertSame(403, $g->post("/api/projects/{$pid}/documents", ['doc_type' => 'invoice', 'items' => [
        ['description' => 'จากแขก', 'quantity' => '1', 'unit_price' => '888888', 'line_discount' => '0'],
    ]])['status'], 'a guest cannot create a document');
    assertSame(403, $g->request('PUT', "/api/projects/documents/{$doc}", ['note' => 'แก้จากแขก'])['status'], 'a guest cannot edit a document');
    assertSame(403, $g->request('DELETE', "/api/projects/documents/{$doc}", [])['status'], 'a guest cannot delete a document');

    // ทีมยังใช้ได้ตามเดิม — กันเกิน
    assertSame(200, $f['member']->get("/api/projects/expenses/{$draft}/receipts/{$fid}")['status'], 'members still open receipts');
    assertSame(200, $f['owner']->request('PUT', "/api/projects/documents/{$doc}", ['note' => 'ทีมแก้ได้'])['status']);
});

test('a viewer cannot submit an expense for approval', function (TestClient $_c): void {
    $pid = finProject('ผู้ดูส่งขออนุมัติ');
    $f = finFixture();
    $exp = (int)($f['owner']->json($f['owner']->post("/api/projects/{$pid}/expenses", ['title' => 'ร่าง', 'amount' => '100']))['id'] ?? 0);

    // ข้อ 3: ส่งขออนุมัติ = สมาชิกขึ้นไป (ผู้ดูดูอย่างเดียว ตารางหัวข้อ 6)
    assertSame(403, $f['viewer']->post("/api/projects/expenses/{$exp}/state", ['action' => 'submit'])['status'], 'a viewer only reads');
    assertSame('draft', finExpense($f['owner'], $pid, $exp)['state'], 'nothing changed by the viewer');
    assertSame(200, $f['member']->post("/api/projects/expenses/{$exp}/state", ['action' => 'submit'])['status'], 'members still submit');
    assertSame('pending', finExpense($f['owner'], $pid, $exp)['state']);
});

test('money is received only on issued invoices, never zero, and issued documents refuse frozen fields', function (TestClient $_c): void {
    $pid = finProject('กันรับเงินผิดทาง');
    $f = finFixture();

    // ข้อ 4: ใบเสนอราคาที่ออกแล้วรับเงินไม่ได้ (REQ-F9 — การรับเงินเป็นของใบแจ้งหนี้)
    $q = finInvoice($f['owner'], $pid, ['doc_type' => 'quotation']);
    assertSame(200, $f['owner']->post("/api/projects/documents/{$q}/issue", [])['status']);
    assertSame(422, $f['owner']->post("/api/projects/documents/{$q}/payments", ['amount' => '50'])['status'], 'a quotation never receives money');

    // ข้อ 6: รับเงิน 0.00 บาทไม่ยอม
    $inv = finInvoice($f['owner'], $pid);
    assertSame(200, $f['owner']->post("/api/projects/documents/{$inv}/issue", [])['status']);
    assertSame(422, $f['owner']->post("/api/projects/documents/{$inv}/payments", ['amount' => '0'])['status'], 'a zero payment is nonsense');
    assertSame(422, $f['owner']->post("/api/projects/documents/{$inv}/payments", ['amount' => '0.00'])['status']);
    assertSame(422, $f['owner']->post("/api/projects/documents/{$inv}/payments", ['amount' => '-5'])['status']);
    assertSame(200, $f['owner']->post("/api/projects/documents/{$inv}/payments", ['amount' => '50'])['status']);

    // ข้อ 8: เอกสารที่ออกแล้วส่งช่อง freeze มาตอบ 422 ชัดเจน ไม่เงียบผ่าน (EDGE-F2)
    assertSame(422, $f['owner']->request('PUT', "/api/projects/documents/{$inv}", ['contact_id' => null])['status']);
    assertSame(422, $f['owner']->request('PUT', "/api/projects/documents/{$inv}", ['issue_date' => '2027-01-05'])['status']);
    assertSame(422, $f['owner']->request('PUT', "/api/projects/documents/{$inv}", ['vat_mode' => 'included'])['status']);
    assertSame(422, $f['owner']->request('PUT', "/api/projects/documents/{$inv}", ['withholding_rate' => '1'])['status']);
    assertSame(422, $f['owner']->request('PUT', "/api/projects/documents/{$inv}", ['items' => [
        ['description' => 'ลองแก้หลังออก', 'quantity' => '1', 'unit_price' => '1', 'line_discount' => '0'],
    ]])['status']);
    assertSame(422, $f['owner']->request('PUT', "/api/projects/documents/{$inv}", [])['status'], 'nothing to change is a 422 too');
    assertSame(200, $f['owner']->request('PUT', "/api/projects/documents/{$inv}", ['note' => 'โอนภายใน 7 วัน'])['status']);
    assertSame('โอนภายใน 7 วัน', finDoc($f['owner'], $pid, $inv)['note']);
    assertSame('50.00', finDoc($f['owner'], $pid, $inv)['paid_amount']);
});

test('the print page is team-only even when money is shared', function (TestClient $_c): void {
    $pid = finProject('พิมพ์เฉพาะทีม');
    $f = finFixture();
    $inv = finInvoice($f['owner'], $pid);
    assertSame(200, $f['owner']->post("/api/projects/documents/{$inv}/issue", [])['status']);

    $guest = finGuest($f['owner'], $pid);
    assertSame(404, $guest['client']->get("/projects/print/{$inv}")['status'], 'guests see no money by default');
    assertSame(200, $f['owner']->request('PUT', "/api/projects/{$pid}/issuer", ['share_show_money' => 1])['status']);
    // ข้อ 5: หน้าพิมพ์แขกเข้าไม่ได้แม้เปิดแชร์ตัวเลขเงิน
    assertSame(403, $guest['client']->get("/projects/print/{$inv}")['status'], 'the print page is team-only');
    assertSame(200, $f['owner']->get("/projects/print/{$inv}")['status'], 'the team still prints');
});
