<?php
// =====================================================
// tests/integration/files_quota_test.php
//
// โควตาไฟล์จากเมนูไฟล์ 150 MB ต่อบัญชี (REQ-3, REQ-4, REQ-5, EDGE-1, EDGE-2):
// นับเฉพาะ origin = 'menu' อัปเกินตอบ 422 พร้อมพื้นที่เหลือ ลบแล้วคืนพื้นที่
// และไฟล์แนบของโปรเจกต์ไม่กินโควตา
// =====================================================

declare(strict_types=1);

require_once ROOT . '/config/database.php';

/**
 * บัญชีใหม่สำหรับกรณีทดสอบหนึ่งกรณี คืน client ที่ล็อกอินแล้วกับ id ของผู้ใช้
 *
 * @return array{0: TestClient, 1: int}
 */
function quotaClient(string $label): array
{
    $username = 'fq_' . $label . '_' . TEST_RUN_ID;
    $client = new TestClient(TEST_BASE_URL);
    $client->login($username, 'TestPass123!');
    $userId = (int)DB::run('SELECT id FROM users WHERE username = ?', [$username])->fetchColumn();
    return [$client, $userId];
}

/** ใส่แถวไฟล์ที่กินโควตาทันที เพื่อไม่ต้องอัปโหลดจนเต็ม 150 MB จริง */
function seedMenuUsage(int $userId, int $bytes): void
{
    DB::run(
        "INSERT INTO files (user_id, name, type, mime_type, file_size, origin)
         VALUES (?, ?, 'file', 'text/plain', ?, 'menu')",
        [$userId, 'seed-' . bin2hex(random_bytes(4)) . '.txt', $bytes]
    );
}

/** รายการไฟล์จริงบนดิสก์ของผู้ใช้ ใช้ยืนยันว่าอัปที่ไม่ผ่านไม่ทิ้งไฟล์ไว้ */
function quotaDiskFiles(int $userId): array
{
    $dir = UPLOAD_DIR . $userId;
    if (!is_dir($dir)) return [];

    $paths = [];
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)
    );
    foreach ($iterator as $file) {
        if ($file->isFile()) $paths[] = $file->getPathname();
    }
    sort($paths);
    return $paths;
}

test('an upload that fits is accepted and usage grows by its size', function (TestClient $_c): void {
    [$client, $userId] = quotaClient('fits');

    $before = (int)($client->json($client->get('/api/files'))['usage'] ?? -1);
    $contents = str_repeat('a', 1234);
    $response = $client->upload('/api/files/upload', 'file', 'fits.txt', $contents);
    assertSame(201, $response['status'], 'a small upload fits: ' . $response['body']);

    $after = (int)($client->json($client->get('/api/files'))['usage'] ?? -1);
    assertSame($before + 1234, $after, 'usage grows by the uploaded size');
    assertSame('menu', DB::run('SELECT origin FROM files WHERE user_id = ? AND name = ?', [$userId, 'fits.txt'])->fetchColumn(),
        'a menu upload is origin menu');
});

test('an upload that would exceed the quota is refused and leaves nothing behind', function (TestClient $_c): void {
    [$client, $userId] = quotaClient('over');
    seedMenuUsage($userId, FILES_QUOTA_BYTES - 500);

    $diskBefore = quotaDiskFiles($userId);
    $response = $client->upload('/api/files/upload', 'file', 'too-big.txt', str_repeat('b', 6000));
    assertSame(422, $response['status'], 'an upload past the quota is refused');

    $error = (string)($client->json($response)['error'] ?? '');
    assertStringContains('พื้นที่ไฟล์เต็ม', $error, 'the message says the space is full');
    assertStringContains('เหลือ', $error, 'the message says how much space is left');

    assertSame(0, (int)DB::run('SELECT COUNT(*) FROM files WHERE user_id = ? AND name = ?', [$userId, 'too-big.txt'])->fetchColumn(),
        'no row is inserted for a refused upload');
    assertSame($diskBefore, quotaDiskFiles($userId), 'no file is written to disk for a refused upload');
});

/**
 * สร้างโปรเจกต์ + งาน แล้วแนบไฟล์ผ่าน endpoint ของโปรเจกต์ คืน [taskId, fileId]
 *
 * @return array{0: int, 1: int}
 */
function quotaAttach(TestClient $client, string $name, string $contents): array
{
    $project = $client->json($client->post('/api/projects', ['name' => 'โควตา ' . $name . ' ' . TEST_RUN_ID]));
    $projectId = (int)($project['id'] ?? ($project['project']['id'] ?? 0));
    assertTrue($projectId > 0, 'project not created');
    $taskId = (int)($client->json($client->post("/api/projects/{$projectId}/tasks", ['title' => 'งาน ' . $name]))['id'] ?? 0);
    assertTrue($taskId > 0, 'task not created');
    $response = $client->upload("/api/projects/tasks/{$taskId}/files", 'file', $name . '.txt', $contents);
    assertSame(201, $response['status'], 'attach: ' . $response['body']);
    return [$taskId, (int)($client->json($response)['file_id'] ?? 0)];
}

/** พื้นที่ที่ API บอก */
function quotaUsage(TestClient $client): int
{
    return (int)($client->json($client->get('/api/files'))['usage'] ?? -1);
}

// CR-1: ไฟล์โปรเจกต์ที่ไม่มีงาน ใบเสร็จ หรือโลโก้ไหนอ้างถึง (เช่นลบงานไปแล้ว) นับโควตา
test('a project-origin file that nothing points to counts against the quota', function (TestClient $_c): void {
    [$client, $userId] = quotaClient('orphan');
    DB::run(
        "INSERT INTO files (user_id, name, type, mime_type, file_size, origin)
         VALUES (?, 'project-orphan.txt', 'file', 'text/plain', ?, 'project')",
        [$userId, FILES_QUOTA_BYTES]
    );

    assertSame(FILES_QUOTA_BYTES, quotaUsage($client), 'an unattached project file is counted');
    $response = $client->upload('/api/files/upload', 'file', 'menu-small.txt', 'menu file');
    assertSame(422, $response['status'], 'so the account is full: ' . $response['body']);
});

test('detaching an attachment makes it count', function (TestClient $_c): void {
    [$client] = quotaClient('detach');
    [$taskId, $fileId] = quotaAttach($client, 'detach', str_repeat('x', 3000));
    assertSame(0, quotaUsage($client), 'an attached file does not count');

    assertSame(200, $client->request('DELETE', "/api/projects/tasks/{$taskId}/files/{$fileId}", [])['status'], 'detach');
    assertSame(3000, quotaUsage($client), 'once detached it counts');
});

test('deleting the task makes its attachment count', function (TestClient $_c): void {
    [$client] = quotaClient('deltask');
    [$taskId] = quotaAttach($client, 'deltask', str_repeat('y', 2500));
    assertSame(200, $client->request('DELETE', "/api/projects/tasks/{$taskId}", [])['status'], 'delete task');
    assertSame(2500, quotaUsage($client), 'the left-over file counts');
});

test('moving an attachment to another folder makes it count', function (TestClient $_c): void {
    [$client] = quotaClient('move');
    [, $fileId] = quotaAttach($client, 'move', str_repeat('z', 1800));
    $moved = $client->request('PUT', "/api/files/{$fileId}/move", ['parent_id' => null]);
    assertSame(200, $moved['status'], 'move to the root: ' . $moved['body']);
    assertSame('menu', DB::run('SELECT origin FROM files WHERE id = ?', [$fileId])->fetchColumn(), 'origin is menu now');
    assertSame(1800, quotaUsage($client), 'the moved file counts');
});

test('a task attachment uploaded through the project endpoint gets origin project', function (TestClient $_c): void {
    [$client, $userId] = quotaClient('attach');

    $project = $client->json($client->post('/api/projects', ['name' => 'โควตาแนบ ' . TEST_RUN_ID]));
    $projectId = (int)($project['id'] ?? ($project['project']['id'] ?? 0));
    assertTrue($projectId > 0, 'project not created');
    $task = $client->json($client->post("/api/projects/{$projectId}/tasks", ['title' => 'งานแนบโควตา']));
    $taskId = (int)($task['id'] ?? 0);
    assertTrue($taskId > 0, 'task not created');

    $response = $client->upload("/api/projects/tasks/{$taskId}/files", 'file', 'attach.txt', 'attachment');
    assertSame(201, $response['status'], 'a member attaches a file: ' . $response['body']);
    $fileId = (int)($client->json($response)['file_id'] ?? 0);

    assertSame('project', DB::run('SELECT origin FROM files WHERE id = ?', [$fileId])->fetchColumn(),
        'the attachment is marked origin project');
    assertSame(0, (int)($client->json($client->get('/api/files'))['usage'] ?? -1),
        'the attachment does not count against the menu quota');
});

test('deleting a file frees its space immediately', function (TestClient $_c): void {
    [$client, $userId] = quotaClient('delete');
    seedMenuUsage($userId, FILES_QUOTA_BYTES - 2000);

    $first = $client->upload('/api/files/upload', 'file', 'first.txt', str_repeat('c', 1000));
    assertSame(201, $first['status'], 'the first upload fits: ' . $first['body']);
    $firstId = (int)($client->json($first)['id'] ?? 0);

    $second = $client->upload('/api/files/upload', 'file', 'second.txt', str_repeat('d', 1500));
    assertSame(422, $second['status'], 'the second upload no longer fits');

    assertSame(200, $client->request('DELETE', '/api/files/' . $firstId, [])['status'], 'the owner deletes the first file');

    $again = $client->upload('/api/files/upload', 'file', 'second.txt', str_repeat('d', 1500));
    assertSame(201, $again['status'], 'after deleting, the upload fits again: ' . $again['body']);
});

test('GET /api/files returns the real usage and the 150 MB quota', function (TestClient $_c): void {
    [$client, $userId] = quotaClient('apilist');
    seedMenuUsage($userId, 4321);

    $data = $client->json($client->get('/api/files'));
    assertSame(4321, (int)($data['usage'] ?? -1), 'usage is the sum of menu file sizes');
    assertSame(157286400, (int)($data['quota'] ?? 0), 'quota is 150 MB in bytes');
});
