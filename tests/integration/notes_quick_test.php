<?php
// =====================================================
// tests/integration/notes_quick_test.php
//
// จดด่วน (โน้ต v2 slice 3, REQ-N1): ข้อความก้อนเดียว → โน้ตจริง หัวข้อจาก
// บรรทัดแรก แท็ก "จดด่วน" อัตโนมัติ เนื้อหาที่เหลือเป็นบล็อก สิทธิ์และกรณีขอบ
// (EDGE-N1 ข้อความคงช่องเป็นพฤติกรรม client, N3 ช่องว่าง, N9 จดพร้อมกัน)
// =====================================================

declare(strict_types=1);

require_once ROOT . '/config/database.php';

function quickClient(): TestClient
{
    static $client = null;
    if ($client === null) {
        $client = new TestClient(TEST_BASE_URL);
        $client->login('nq_owner_' . TEST_RUN_ID, 'TestPass123!');
    }
    return $client;
}

test('quick capture becomes a real note: title, tag and a body block', function (TestClient $_c): void {
    $c = quickClient();
    $title = 'หัวข้อจดด่วน ' . TEST_RUN_ID;
    $res = $c->json($c->post('/api/notes/quick', [
        'text' => $title . "\nเนื้อหาบรรทัดแรก\nเนื้อหาบรรทัดสอง",
    ]));
    assertTrue(($res['id'] ?? 0) > 0, 'note id returned');

    // หัวข้อโผล่ในลิสต์เมื่อค้นด้วยช่องค้นเดิม
    $notes = $c->json($c->get('/api/notes?search=' . rawurlencode($title)));
    $found = false;
    foreach ($notes['notes'] ?? [] as $n) {
        if (($n['title'] ?? '') === $title) $found = true;
    }
    assertTrue($found, 'the note appears in the notes list');

    // แท็ก "จดด่วน" ถูกสร้างให้เอง (สร้างครั้งแรกของบัญชี)
    $tags = $c->json($c->get('/api/notes/tags'));
    $tagged = false;
    foreach ($tags['tags'] ?? [] as $t) {
        if (($t['name'] ?? '') === 'จดด่วน') $tagged = true;
    }
    assertTrue($tagged, 'the quick-capture tag exists');

    // เนื้อหาที่เหลืออยู่ในบล็อกข้อความหนึ่งบล็อก
    $blocks = $c->json($c->get('/api/notes/' . $res['id'] . '/blocks'));
    assertSame(1, count($blocks['blocks'] ?? []), 'one body block');
    assertTrue(str_contains($blocks['blocks'][0]['content'] ?? '', 'เนื้อหาบรรทัดแรก'), 'first body line kept');
    assertTrue(str_contains($blocks['blocks'][0]['content'] ?? '', 'เนื้อหาบรรทัดสอง'), 'second body line kept');
});

test('a single line becomes a title-only note without body blocks', function (TestClient $_c): void {
    $c = quickClient();
    $res = $c->json($c->post('/api/notes/quick', ['text' => 'โน้ตบรรทัดเดียว ' . TEST_RUN_ID]));
    $blocks = $c->json($c->get('/api/notes/' . $res['id'] . '/blocks'));
    assertSame([], $blocks['blocks'] ?? [], 'no body block for a single line');
});

test('empty text and a list payload are refused with 422', function (TestClient $_c): void {
    $c = quickClient();
    assertSame(422, $c->post('/api/notes/quick', ['text' => ''])['status'], 'empty text');
    assertSame(422, $c->post('/api/notes/quick', ['text' => ['ไม่ใช่ข้อความ']])['status'], 'a list is not text');
});

test('text longer than 5000 characters is refused with 422', function (TestClient $_c): void {
    $c = quickClient();
    assertSame(422, $c->post('/api/notes/quick', ['text' => str_repeat('ก', 5001)])['status'], 'too long');
});

test('a long first line is cut to the same 255-character title limit as the editor', function (TestClient $_c): void {
    $c = quickClient();
    $res = $c->json($c->post('/api/notes/quick', ['text' => str_repeat('ย', 300) . "\nเนื้อหาเกินหัวข้อ"]));
    assertSame(255, mb_strlen($res['title'] ?? ''), 'title cut at 255');
    $blocks = $c->json($c->get('/api/notes/' . $res['id'] . '/blocks'));
    assertTrue(str_contains($blocks['blocks'][0]['content'] ?? '', 'เนื้อหาเกินหัวข้อ'), 'body intact');
});

test('two quick captures make two separate notes (EDGE-N9)', function (TestClient $_c): void {
    $c = quickClient();
    $a = $c->json($c->post('/api/notes/quick', ['text' => 'จดซ้อน A ' . TEST_RUN_ID]));
    $b = $c->json($c->post('/api/notes/quick', ['text' => 'จดซ้อน B ' . TEST_RUN_ID]));
    assertTrue($a['id'] !== $b['id'], 'separate notes');
});

test('a guest on a project share link cannot quick capture (401 at the login gate)', function (TestClient $_c): void {
    $owner = new TestClient(TEST_BASE_URL);
    $owner->login('nq_share_' . TEST_RUN_ID, 'TestPass123!');
    $projectId = (int)($owner->json($owner->post('/api/projects', ['name' => 'จดด่วนแขก ' . TEST_RUN_ID]))['id'] ?? 0);
    assertTrue($projectId > 0, 'fixture project created');
    $token = (string)($owner->json($owner->post("/api/projects/{$projectId}/share", ['share_role' => 'Viewer']))['share_token'] ?? '');
    assertTrue($token !== '', 'share token issued');

    $guest = new TestClient(TEST_BASE_URL);
    $guest->get('/project/shared/' . $token);
    $guest->get('/projects'); // เปิดโหมดแขกและรับ CSRF token

    // แขกยังไม่ล็อกอินถูกด่าน requireLogin ตอบ 401 เหมือน endpoint เขียนอื่นของแอป
    // (โหมดแชร์แบบล็อกอินแล้วแต่อ่านอย่างเดียวตอบ 403 ที่ตัว endpoint เอง)
    assertSame(401, $guest->post('/api/notes/quick', ['text' => 'แขกจดไม่ได้'])['status'], 'guest refused');
});

test('a signed-in visitor in share mode cannot quick capture (403)', function (TestClient $_c): void {
    $owner = new TestClient(TEST_BASE_URL);
    $owner->login('nq_appshare_' . TEST_RUN_ID, 'TestPass123!');
    $share = $owner->json($owner->post('/api/app-shares', [
        'label' => 'โน้ตแชร์ ' . TEST_RUN_ID,
        'menus' => ['notes'],
    ]));
    $token = (string)($share['token'] ?? '');
    assertTrue($token !== '', 'app share token issued');

    $visitor = new TestClient(TEST_BASE_URL);
    $visitor->get('/shared/' . $token); // เปิดโหมดแชร์แบบล็อกอินผ่าน (อ่านอย่างเดียว)
    $visitor->get('/notes');            // รับ CSRF token ในโหมดแชร์

    assertSame(403, $visitor->post('/api/notes/quick', ['text' => 'โหมดแชร์จดไม่ได้'])['status'], 'share mode refused');
});
