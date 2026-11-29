<?php
// =====================================================
// tests/integration/notes_search_test.php
//
// ค้นหาในหน้าโน้ต (โน้ต v2 slice 4, REQ-N3, CR-2): ช่องเดียวค้นหัวข้อ + เนื้อหา
// + ชื่อแท็ก จับคำไทยย่อยได้ (LIKE ไม่ใช่ FULLTEXT) โน้ตเข้ารหัสค้นได้เฉพาะ
// หัวข้อ snippet ตัดรอบคำค้น และเกณฑ์ความเร็ว 1,000 โน้ต < 300ms
// =====================================================

declare(strict_types=1);

require_once ROOT . '/config/database.php';

function searchClient(): TestClient
{
    static $client = null;
    if ($client === null) {
        $client = new TestClient(TEST_BASE_URL);
        $client->login('ns_owner_' . TEST_RUN_ID, 'TestPass123!');
    }
    return $client;
}

function searchMakeNote(TestClient $c, string $title, string $body = '', bool $encrypted = false, string $password = ''): int
{
    $res = $c->json($c->post('/api/notes', ['title' => $title, 'is_encrypted' => $encrypted, 'password' => $password]));
    $id = (int)($res['note']['id'] ?? 0);
    if ($body !== '') {
        if ($encrypted) $c->post("/api/notes/{$id}/verify", ['password' => $password]);
        $c->post("/api/notes/{$id}/blocks", ['type' => 'text', 'content' => $body, 'password' => $encrypted ? $password : null]);
    }
    return $id;
}

test('search finds a Thai word inside the note body (CR-2: LIKE not FULLTEXT)', function (TestClient $_c): void {
    $c = searchClient();
    $id = searchMakeNote($c, 'โน้ตเก็บใบเสร็จ ' . TEST_RUN_ID, 'เก็บใบเสร็จต้นฉบับในโฟลเดอร์บัญชี 2026');

    // คำค้นอยู่ "กลางคำ" ของเนื้อหา — FULLTEXT จับไม่ได้ LIKE จับได้ (CR-2)
    $res = $c->json($c->get('/api/notes?search=' . rawurlencode('ใบเสร็จ')));
    $found = array_values(array_filter($res['notes'] ?? [], fn($n) => (int)$n['id'] === $id));
    assertSame(1, count($found), 'the note matches by body text');
    assertSame('โน้ตเก็บใบเสร็จ ' . TEST_RUN_ID, $found[0]['title']);

    // snippet ตัดรอบคำค้น ให้การ์ดโชว์บรรทัดที่เจอ
    assertTrue(str_contains($found[0]['snippet'] ?? '', 'ใบเสร็จ'), 'the snippet carries the matched word');
});

test('titles and tag names are searchable in the same box', function (TestClient $_c): void {
    $c = searchClient();
    $byTitle = searchMakeNote($c, 'หัวข้อพิเศษทดสอบค้น ' . TEST_RUN_ID);
    $byTag = searchMakeNote($c, 'โน้ตมีแท็ก ' . TEST_RUN_ID);
    $c->request('PUT', "/api/notes/{$byTag}", ['tags' => ['งานรายงาน' . TEST_RUN_ID]]);

    $res = $c->json($c->get('/api/notes?search=' . rawurlencode('หัวข้อพิเศษ')));
    assertTrue(arrayany($res['notes'] ?? [], fn($n) => (int)$n['id'] === $byTitle), 'title match');
    $res = $c->json($c->get('/api/notes?search=' . rawurlencode('งานรายงาน')));
    assertTrue(arrayany($res['notes'] ?? [], fn($n) => (int)$n['id'] === $byTag), 'tag name match');
});

/** @param list<array<string, mixed>> $list */
function arrayany(array $list, callable $pred): bool
{
    foreach ($list as $item) if ($pred($item)) return true;
    return false;
}

test('an encrypted note matches by title only, never by its encrypted body', function (TestClient $_c): void {
    $c = searchClient();
    $id = searchMakeNote($c, 'โน้ตลับค้นหัวข้อ ' . TEST_RUN_ID, 'คำลับที่ต้องไม่ถูกค้นเจอ', true, 'SearchPass123!');

    $res = $c->json($c->get('/api/notes?search=' . rawurlencode('คำลับที่ต้องไม่ถูกค้นเจอ')));
    assertFalse(arrayany($res['notes'] ?? [], fn($n) => (int)$n['id'] === $id), 'the encrypted body is not searchable');

    $res = $c->json($c->get('/api/notes?search=' . rawurlencode('โน้ตลับค้นหัวข้อ')));
    assertTrue(arrayany($res['notes'] ?? [], fn($n) => (int)$n['id'] === $id), 'the encrypted title is searchable');
});

test('1,000 notes answer a body search within 300ms', function (TestClient $_c): void {
    $c = searchClient();
    $ownerId = (int)DB::run('SELECT id FROM users WHERE username = ?', ['ns_owner_' . TEST_RUN_ID])->fetchColumn();
    assertTrue($ownerId > 0, 'benchmark user exists');

    // เติม 1,000 โน้ตผ่านฐานข้อมูลตรง ๆ ให้เร็วพอ แล้ววัดคำขอจริงผ่าน HTTP
    $insertNote = DB::conn()->prepare(
        'INSERT INTO notes (user_id, title, created_at, updated_at) VALUES (?, ?, NOW(), NOW())'
    );
    $insertBlock = DB::conn()->prepare(
        'INSERT INTO note_blocks (note_id, type, content, position) VALUES (?, "text", ?, 0)'
    );
    $needleId = null;
    for ($i = 1; $i <= 1000; $i++) {
        $insertNote->execute([$ownerId, 'โน้ตเติมเพื่อวัดความเร็ว ' . $i . ' ' . TEST_RUN_ID]);
        $noteId = (int)DB::conn()->lastInsertId();
        $content = 'เนื้อหาปลอมข้อที่ ' . $i . ' ไม่มีอะไรพิเศษ';
        if ($i === 500) {
            $content = 'ข้อนี้มีคำว่า เข็มขัดหนังแท้ ซ่อนอยู่ ' . TEST_RUN_ID;
            $needleId = $noteId;
        }
        $insertBlock->execute([$noteId, $content]);
    }
    assertTrue($needleId !== null, 'the needle note was inserted');

    $start = microtime(true);
    $res = $c->json($c->get('/api/notes?search=' . rawurlencode('เข็มขัดหนังแท้')));
    $elapsed = microtime(true) - $start;

    assertTrue(arrayany($res['notes'] ?? [], fn($n) => (int)$n['id'] === $needleId), 'the needle note is found among 1,000');
    assertTrue($elapsed < 0.3, sprintf('answered within 300ms (%.0fms with 1,000 notes)', $elapsed * 1000));

    // เก็บกวาดของที่เติมเพื่อไม่ให้ฐานทดสอบบวมข้ามรอบ
    DB::run("DELETE FROM notes WHERE user_id = ? AND title LIKE 'โน้ตเติมเพื่อวัดความเร็ว %'", [$ownerId]);
});
