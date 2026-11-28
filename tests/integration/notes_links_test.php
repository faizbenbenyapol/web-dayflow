<?php
// =====================================================
// tests/integration/notes_links_test.php
//
// การโยงของโน้ต (โน้ต v2 slice 5, REQ-N4–N6, EDGE-N4–N8):
// โยงจากข้อความ [[ชื่อโน้ต]] คำนวณใหม่ทุกครั้งที่บล็อกถูกบันทึก,
// backlinks, ชื่อซ้ำ, โน้ตเข้ารหัส, โยงงาน และสิทธิ์ id ของคนอื่น
// =====================================================

declare(strict_types=1);

require_once ROOT . '/config/database.php';

function linksClient(): TestClient
{
    static $client = null;
    if ($client === null) {
        $client = new TestClient(TEST_BASE_URL);
        $client->login('nl_owner_' . TEST_RUN_ID, 'TestPass123!');
    }
    return $client;
}

/** สร้างโน้ตและคืน id */
function nlMakeNote(TestClient $c, string $title, bool $encrypted = false, string $password = ''): int
{
    $res = $c->json($c->post('/api/notes', ['title' => $title, 'is_encrypted' => $encrypted, 'password' => $password]));
    return (int)($res['note']['id'] ?? 0);
}

/** เพิ่มบล็อกข้อความและคืน id */
function nlAddText(TestClient $c, int $noteId, string $content): int
{
    $res = $c->json($c->post("/api/notes/{$noteId}/blocks", ['type' => 'text', 'content' => $content]));
    return (int)($res['id'] ?? 0);
}

/** @return list<array{id: int, title: string, is_encrypted: int}> */
function nlOutgoing(TestClient $c, int $noteId): array
{
    return $c->json($c->get("/api/notes/{$noteId}/links"))['outgoing'] ?? [];
}

test('typing [[title]] in a text block links to that note', function (TestClient $_c): void {
    $c = linksClient();
    $a = nlMakeNote($c, 'โน้ตต้นทาง ' . TEST_RUN_ID);
    $b = nlMakeNote($c, 'โน้ตปลายทาง ' . TEST_RUN_ID);

    nlAddText($c, $a, 'อ่านต่อที่ [[โน้ตปลายทาง ' . TEST_RUN_ID . ']] แล้วสรุปมาบอก');
    $out = nlOutgoing($c, $a);
    assertSame(1, count($out), 'one outgoing link');
    assertSame($b, (int)$out[0]['id'], 'it points at the right note');

    // backlinks: โน้ตปลายทางเห็นโน้ตต้นทาง
    $inc = $c->json($c->get("/api/notes/{$b}/links"))['incoming'] ?? [];
    assertSame(1, count($inc), 'one incoming link');
    assertSame($a, (int)$inc[0]['id'], 'it points back at the source');
});

test('editing the text away removes the link (links follow the content)', function (TestClient $_c): void {
    $c = linksClient();
    $a = nlMakeNote($c, 'เก็บข้อความ ' . TEST_RUN_ID);
    $b = nlMakeNote($c, 'จุดหมาย ' . TEST_RUN_ID);
    $blockId = nlAddText($c, $a, 'โยงไป [[จุดหมาย ' . TEST_RUN_ID . ']]');
    assertSame(1, count(nlOutgoing($c, $a)));

    // แก้ข้อความให้ไม่มี [[ ]] แล้วการโยงหาย
    $c->request('PUT', "/api/notes/{$a}/blocks/{$blockId}", ['type' => 'text', 'content' => 'ไม่มีการโยงแล้ว']);
    assertSame([], nlOutgoing($c, $a), 'the link follows the text');
});

test('a note does not link to itself (EDGE-N4)', function (TestClient $_c): void {
    $c = linksClient();
    $a = nlMakeNote($c, 'โน้ตตัวเอง ' . TEST_RUN_ID);
    nlAddText($c, $a, 'อ่านที่ [[โน้ตตัวเอง ' . TEST_RUN_ID . ']] อีกที');
    assertSame([], nlOutgoing($c, $a), 'no self link');
});

test('duplicate titles resolve to the oldest note (EDGE-N7)', function (TestClient $_c): void {
    $c = linksClient();
    $first = nlMakeNote($c, 'ชื่อซ้ำ ' . TEST_RUN_ID);
    $second = nlMakeNote($c, 'ชื่อซ้ำ ' . TEST_RUN_ID);
    assertTrue($second > $first, 'two notes with the same title');

    $from = nlMakeNote($c, 'ตัวโยง ' . TEST_RUN_ID);
    nlAddText($c, $from, 'ดู [[ชื่อซ้ำ ' . TEST_RUN_ID . ']]');
    $out = nlOutgoing($c, $from);
    assertSame(1, count($out), 'one link despite duplicate titles');
    assertSame($first, (int)$out[0]['id'], 'the oldest note wins');
});

test('a renamed target keeps the link until the source text is edited again', function (TestClient $_c): void {
    $c = linksClient();
    $a = nlMakeNote($c, 'โน้ต A ' . TEST_RUN_ID);
    $b = nlMakeNote($c, 'โน้ต B ' . TEST_RUN_ID);
    nlAddText($c, $a, 'ไปที่ [[โน้ต B ' . TEST_RUN_ID . ']]');
    assertSame(1, count(nlOutgoing($c, $a)));

    // เจ้าของเปลี่ยนชื่อโน้ตปลายทาง: แถวโยงยังอยู่ (ชี้ตาม id) แต่ข้อความเก่าไม่ตรง
    $c->request('PUT', "/api/notes/{$b}", ['title' => 'โน้ต B เปลี่ยนชื่อ ' . TEST_RUN_ID]);
    assertSame(1, count(nlOutgoing($c, $a)), 'the link row survives a rename');

    // พอแก้ข้อความใน A อีกครั้ง คำนวณใหม่จากข้อความจริง การโยงเก่าจึงหาย
    nlAddText($c, $a, 'ข้อความใหม่ ไม่มีการโยง');
    assertSame([], nlOutgoing($c, $a), 'recompute follows the real text');
});

test('an encrypted note can be linked to but cannot derive links from its text', function (TestClient $_c): void {
    $c = linksClient();
    $plain = nlMakeNote($c, 'โน้ตธรรมดา ' . TEST_RUN_ID);
    $secret = nlMakeNote($c, 'โน้ตลับ ' . TEST_RUN_ID, true, 'SecretPass123!');

    // โน้ตธรรมดาโยงเข้าหาโน้ตลับได้ (ชื่อไม่ได้ถูกเข้ารหัส)
    nlAddText($c, $plain, 'ดูที่ [[โน้ตลับ ' . TEST_RUN_ID . ']]');
    $out = nlOutgoing($c, $plain);
    assertSame(1, count($out), 'link to the encrypted target exists');
    assertSame($secret, (int)$out[0]['id'], 'it points at the encrypted note');

    // โน้ตลับเขียนข้อความ [[ ]] ไม่ได้ผล เพราะเซิร์ฟเวอร์อ่านเนื้อหาเข้ารหัสไม่ได้
    $c->post("/api/notes/{$secret}/verify", ['password' => 'SecretPass123!']);
    $c->post("/api/notes/{$secret}/blocks", ['type' => 'text', 'content' => 'ไปที่ [[โน้ตธรรมดา ' . TEST_RUN_ID . ']]', 'password' => 'SecretPass123!']);
    assertSame([], $c->json($c->get("/api/notes/{$secret}/links"))['outgoing'] ?? ['x'], 'encrypted notes derive no links');
});

test('task links: add, toggle off, and 404 that cannot tell other ids apart (EDGE-N8)', function (TestClient $_c): void {
    $c = linksClient();
    $noteId = nlMakeNote($c, 'โน้ตมีงาน ' . TEST_RUN_ID);
    $projectId = (int)($c->json($c->post('/api/projects', ['name' => 'โปรเจคโยงงาน ' . TEST_RUN_ID]))['id'] ?? 0);
    $taskId = (int)($c->json($c->post("/api/projects/{$projectId}/tasks", ['title' => 'งานโยงโน้ต']))['id'] ?? 0);
    assertTrue($taskId > 0, 'fixture task created');

    $c->post("/api/notes/{$noteId}/tasks", ['task_id' => $taskId]);
    $tasks = $c->json($c->get("/api/notes/{$noteId}/links"))['tasks'] ?? [];
    assertSame(1, count($tasks), 'one linked task');
    assertSame($taskId, (int)$tasks[0]['id'], 'the right task');
    assertTrue(($tasks[0]['project_name'] ?? '') !== '', 'the project name travels for the panel');

    // ผูกซ้ำเงียบ ๆ
    $c->post("/api/notes/{$noteId}/tasks", ['task_id' => $taskId]);
    assertSame(1, count($c->json($c->get("/api/notes/{$noteId}/links"))['tasks'] ?? []), 'still one after a repeat');

    // ถอดการโยง
    $c->request('DELETE', "/api/notes/{$noteId}/tasks/{$taskId}", []);
    assertSame([], $c->json($c->get("/api/notes/{$noteId}/links"))['tasks'] ?? ['x'], 'unlinked');

    // id ของงานคนอื่นกับ id ที่ไม่มีตอบ 404 ข้อความเดียวกัน
    $other = new TestClient(TEST_BASE_URL);
    $other->login('nl_out_' . TEST_RUN_ID, 'TestPass123!');
    $otherProjectId = (int)($other->json($other->post('/api/projects', ['name' => 'โปรเจคคนอื่น ' . TEST_RUN_ID]))['id'] ?? 0);
    $otherTaskId = (int)($other->json($other->post("/api/projects/{$otherProjectId}/tasks", ['title' => 'งานคนอื่น']))['id'] ?? 0);
    $mine = $c->post("/api/notes/{$noteId}/tasks", ['task_id' => $otherTaskId]);
    $gone = $c->post("/api/notes/{$noteId}/tasks", ['task_id' => 999999999]);
    assertSame(404, $mine['status'], 'a foreign task is 404');
    assertSame(404, $gone['status'], 'a missing task is 404');
    assertSame($c->json($mine)['error'] ?? '', $c->json($gone)['error'] ?? '', 'identical message');
});

test('deleting the task removes the link rows with it (EDGE-N8 cascade)', function (TestClient $_c): void {
    $c = linksClient();
    $noteId = nlMakeNote($c, 'โน้ตรอลบงาน ' . TEST_RUN_ID);
    $projectId = (int)($c->json($c->post('/api/projects', ['name' => 'โปรเจคลบงาน ' . TEST_RUN_ID]))['id'] ?? 0);
    $taskId = (int)($c->json($c->post("/api/projects/{$projectId}/tasks", ['title' => 'งานจะถูกลบ']))['id'] ?? 0);
    $c->post("/api/notes/{$noteId}/tasks", ['task_id' => $taskId]);
    assertSame(1, count($c->json($c->get("/api/notes/{$noteId}/links"))['tasks'] ?? []));

    $c->request('DELETE', "/api/projects/tasks/{$taskId}", []);
    assertSame([], $c->json($c->get("/api/notes/{$noteId}/links"))['tasks'] ?? ['x'], 'cascade cleaned the link');
});

test('notes for a task only list the caller\'s own notes', function (TestClient $_c): void {
    $c = linksClient();
    $other = new TestClient(TEST_BASE_URL);
    $other->login('nl_out2_' . TEST_RUN_ID, 'TestPass123!');
    $projectId = (int)($c->json($c->post('/api/projects', ['name' => 'โปรเจคแชร์โน้ต ' . TEST_RUN_ID]))['id'] ?? 0);
    // เจ้าของเป็นคนชวนสมาชิก (ผู้ดูแลขึ้นไปเท่านั้นถึงชวนได้)
    $c->post("/api/projects/{$projectId}/members", ['email_or_username' => 'nl_out2_' . TEST_RUN_ID, 'role' => 'Editor']);
    $taskId = (int)($c->json($c->post("/api/projects/{$projectId}/tasks", ['title' => 'งานร่วม']))['id'] ?? 0);

    $myNote = nlMakeNote($c, 'โน้ตของเจ้าของ ' . TEST_RUN_ID);
    $c->post("/api/notes/{$myNote}/tasks", ['task_id' => $taskId]);
    $theirNote = nlMakeNote($other, 'โน้ตของสมาชิก ' . TEST_RUN_ID);
    $other->post("/api/notes/{$theirNote}/tasks", ['task_id' => $taskId]);

    $mine = $c->json($c->get("/api/notes/by-task/{$taskId}"))['notes'] ?? [];
    $theirs = $other->json($other->get("/api/notes/by-task/{$taskId}"))['notes'] ?? [];
    assertSame(1, count($mine), 'the owner sees only their note');
    assertSame($myNote, (int)$mine[0]['id'], 'the right note');
    assertSame(1, count($theirs), 'the member sees only their note');
    assertSame($theirNote, (int)$theirs[0]['id'], 'the right note for the member');
});

test('another user cannot read or change my note links', function (TestClient $_c): void {
    $c = linksClient();
    $noteId = nlMakeNote($c, 'โน้ตส่วนตัว ' . TEST_RUN_ID);
    $other = new TestClient(TEST_BASE_URL);
    $other->login('nl_out3_' . TEST_RUN_ID, 'TestPass123!');

    assertSame(404, $other->get("/api/notes/{$noteId}/links")['status'], 'foreign note is 404');
    $missing = $other->get('/api/notes/999999999/links');
    assertSame(404, $missing['status'], 'missing note is 404');
    assertSame($other->get("/api/notes/{$noteId}/links")['body']['error'] ?? '', $missing['body']['error'] ?? '', 'identical message');
});
