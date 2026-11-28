<?php
// =====================================================
// tests/integration/project_bugs_test.php
//
// ช่องข้อมูลบั๊ก ส่วนของระบบ และลิงก์ภายนอกของงานซอฟต์แวร์ (REQ-S9, REQ-S10)
// ตรวจทั้งกฎของค่า (severity ตัวยาว รูปแบบ URL) การซ้ำของชื่อแบบวรรณยุกต์ไทย
// สิทธิ์ของบทบาท และสิ่งที่แขกลิงก์แชร์มองเห็น (D-5)
// ทุก test สร้างโปรเจคใหม่ของตัวเอง ผลของ test ก่อนหน้าจึงไหลไปทับไม่ได้
// =====================================================

declare(strict_types=1);

require_once ROOT . '/config/database.php';

/**
 * ผู้ใช้ของชุดนี้ (เจ้าของ สมาชิก ผู้ดู คนนอก) สร้างครั้งเดียวต่อการรัน
 *
 * @return array<string, mixed>
 */
function bugFixture(): array
{
    static $f = null;
    if ($f !== null) return $f;

    $make = static function (string $role): array {
        $username = 'bug_' . $role . '_' . TEST_RUN_ID;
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
 * สร้างโปรเจคซอฟต์แวร์ใหม่พร้อมสมาชิกและผู้ดู แล้วคืนรหัส
 * (คนนอกยังเป็นคนนอกเพราะไม่ได้ถูกเชิญ)
 *
 * @throws RuntimeException เมื่อสร้างไม่สำเร็จ
 */
function bugProject(string $label): int
{
    $f = bugFixture();
    $res = $f['owner']->post('/api/projects', ['name' => $label . ' ' . TEST_RUN_ID, 'type' => 'software']);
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
 * โปรเจคที่ใช้ร่วมของชุดทดสอบแขก: มีสมาชิก ผู้ดู งานบั๊ก งานธรรมดา
 * และแขกลิงก์แชร์สิทธิ์แก้ไข (share_role Editor) สร้างครั้งเดียวต่อการรัน
 *
 * @return array<string, mixed>
 */
function bugShared(): array
{
    static $p = null;
    if ($p !== null) return $p;
    $f = bugFixture();

    $res = $f['owner']->post('/api/projects', ['name' => 'บั๊กกับแขก ' . TEST_RUN_ID, 'type' => 'software']);
    if ($res['status'] !== 201) {
        throw new RuntimeException('shared project create failed: ' . $res['body']);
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

    $bugTask = $f['owner']->post("/api/projects/{$projectId}/tasks", [
        'title' => 'บั๊กตัวแรก', 'kind' => 'bug', 'severity' => 'critical',
        'repro_steps' => '1. เปิดหน้า', 'expected' => 'ทำงาน', 'actual' => 'พัง', 'environment' => 'Safari 18',
    ]);
    if ($bugTask['status'] !== 201) {
        throw new RuntimeException('bug task create failed: ' . $bugTask['body']);
    }
    $plainTask = $f['owner']->post("/api/projects/{$projectId}/tasks", ['title' => 'งานธรรมดา', 'kind' => 'task']);
    if ($plainTask['status'] !== 201) {
        throw new RuntimeException('task create failed: ' . $plainTask['body']);
    }

    $share = $f['owner']->json($f['owner']->post("/api/projects/{$projectId}/share", ['share_role' => 'Editor']));
    $guest = new TestClient(TEST_BASE_URL);
    $guest->get('/project/shared/' . ($share['share_token'] ?? ''));
    $guest->get('/projects');

    return $p = [
        'projectId' => $projectId,
        'bugId'     => (int)($f['owner']->json($bugTask)['id'] ?? 0),
        'plainId'   => (int)($f['owner']->json($plainTask)['id'] ?? 0),
        'guest'     => $guest,
    ];
}

/**
 * สร้างงานผ่าน API แล้วคืนรหัสงาน
 *
 * @param array<string, mixed> $body ข้อมูลงาน
 * @throws RuntimeException เมื่อสร้างไม่สำเร็จ
 */
function bugTaskId(TestClient $client, int $projectId, array $body): int
{
    $res = $client->post("/api/projects/{$projectId}/tasks", $body);
    if ($res['status'] !== 201) {
        throw new RuntimeException('task create failed: ' . $res['body']);
    }
    return (int)($client->json($res)['id'] ?? 0);
}

/**
 * payload ของรายการงานที่คนหนึ่งเห็น
 *
 * @return array<string, mixed>
 */
function bugPayload(TestClient $client, int $projectId): array
{
    return $client->json($client->get("/api/projects/{$projectId}/tasks"));
}

/**
 * งานหนึ่งงานจาก payload ของรายการงาน
 *
 * @return array<string, mixed>
 */
function bugTaskIn(TestClient $client, int $projectId, int $taskId): array
{
    $found = array_values(array_filter(
        bugPayload($client, $projectId)['tasks'],
        static fn(array $t): bool => (int)$t['id'] === $taskId
    ));
    return $found[0] ?? [];
}

/**
 * ค่าคอลัมน์บั๊กหนึ่งคอลัมน์ของงานหนึ่งอ่านตรงจากฐานข้อมูล
 *
 * @return mixed ค่าจากฐานข้อมูล (string|null)
 */
function bugColumn(int $taskId, string $field): mixed
{
    return DB::run("SELECT `$field` FROM project_tasks WHERE id = ?", [$taskId])->fetchColumn();
}

/**
 * เพิ่มลิงก์ผ่าน API ของงาน tid เรียกด้วยอาร์กิวเมนต์ตัวที่สี่ = ส่ง label ไปด้วย
 *
 * @param mixed $url URL (อาจเป็นค่าผิดรูปได้)
 * @return array{status: int, body: string, headers: string}
 */
function bugAddLink(TestClient $client, int $taskId, mixed $url, mixed $label = null): array
{
    $body = ['url' => $url];
    if (func_num_args() > 3) $body['label'] = $label;
    return $client->post("/api/projects/tasks/{$taskId}/links", $body);
}

/* ── ข้อมูลบั๊ก (REQ-S9) ── */

test('a bug carries its severity and details from the create call to the board payload', function (TestClient $_c): void {
    $pid = bugProject('บั๊กที่กรอกครบ');
    $f = bugFixture();
    $bugId = bugTaskId($f['owner'], $pid, [
        'title' => 'บั๊กกรอกครบ', 'kind' => 'bug', 'severity' => 'critical',
        'repro_steps' => '1. เปิดหน้า', 'expected' => 'ทำงาน', 'actual' => 'พัง', 'environment' => 'Safari 18',
    ]);

    $bug = bugTaskIn($f['owner'], $pid, $bugId);
    assertSame('bug', $bug['kind']);
    assertSame('critical', $bug['severity']);
    assertSame('1. เปิดหน้า', $bug['repro_steps']);
    assertSame('ทำงาน', $bug['expected']);
    assertSame('พัง', $bug['actual']);
    assertSame('Safari 18', $bug['environment']);
    assertSame('critical', bugColumn($bugId, 'severity'), 'stored as the enum value');
});

test('a task that is not a bug keeps its bug fields empty and a bad severity is refused', function (TestClient $_c): void {
    $pid = bugProject('ความรุนแรงผิดกฎ');
    $f = bugFixture();
    $bugId = bugTaskId($f['owner'], $pid, ['title' => 'บั๊กตั้งค่า', 'kind' => 'bug', 'severity' => 'critical']);
    $plainId = bugTaskId($f['owner'], $pid, ['title' => 'งานธรรมดา', 'kind' => 'task']);

    $plain = bugTaskIn($f['owner'], $pid, $plainId);
    assertSame(null, $plain['severity'], 'a plain task is not a bug');
    assertSame(null, $plain['repro_steps'], 'nothing is stored without a value');

    foreach (['urgent', ['high'], true, 3] as $bad) {
        $res = $f['owner']->request('PUT', '/api/projects/tasks/' . $bugId, ['severity' => $bad]);
        assertSame(422, $res['status'], 'severity ' . json_encode($bad) . ' → ' . $res['body']);
        assertStringContains('ความรุนแรงไม่ถูกต้อง', $res['body']);
    }
    // ช่องว่างหัวท้ายถูกตัดก่อนเทียบ "high " จึงเป็น high ที่รับได้
    assertSame(200, $f['owner']->request('PUT', '/api/projects/tasks/' . $bugId, ['severity' => 'high '])['status']);
    assertSame('high', bugColumn($bugId, 'severity'), 'stored trimmed');
    assertSame(200, $f['owner']->request('PUT', '/api/projects/tasks/' . $bugId, ['severity' => 'critical'])['status']);
    assertSame('critical', bugColumn($bugId, 'severity'), 'put back for the later tests');
});

test('bug text fields are limited: environment to 255 and the rest to 5,000 characters', function (TestClient $_c): void {
    $pid = bugProject('ตัวยาวของบั๊ก');
    $f = bugFixture();
    $bugId = bugTaskId($f['owner'], $pid, ['title' => 'บั๊กตัวยาว', 'kind' => 'bug']);

    $res = $f['owner']->request('PUT', '/api/projects/tasks/' . $bugId, ['environment' => str_repeat('x', 256)]);
    assertSame(422, $res['status'], $res['body']);
    assertStringContains('สภาพแวดล้อมยาวได้ไม่เกิน 255', $res['body']);

    $res = $f['owner']->request('PUT', '/api/projects/tasks/' . $bugId, ['repro_steps' => str_repeat('x', 5001)]);
    assertSame(422, $res['status'], $res['body']);
    assertStringContains('ขั้นตอนทำซ้ำยาวได้ไม่เกิน 5,000', $res['body']);

    assertSame(200, $f['owner']->request('PUT', '/api/projects/tasks/' . $bugId, [
        'environment' => str_repeat('x', 255), 'repro_steps' => str_repeat('x', 5000),
    ])['status'], 'the limits themselves are fine');
});

test('updating and clearing bug fields works through the task edit', function (TestClient $_c): void {
    $pid = bugProject('แก้บั๊กผ่านงาน');
    $f = bugFixture();
    $bugId = bugTaskId($f['owner'], $pid, ['title' => 'บั๊กแก้ค่า', 'kind' => 'bug', 'severity' => 'critical']);

    assertSame(200, $f['member']->request('PUT', "/api/projects/tasks/{$bugId}", ['severity' => 'low'])['status']);
    assertSame('low', bugColumn($bugId, 'severity'), 'a member edits bug fields too');

    assertSame(200, $f['member']->request('PUT', "/api/projects/tasks/{$bugId}", [
        'expected' => "  กลับมาเหมือนเดิม  ", 'actual' => '',
    ])['status']);
    assertSame('กลับมาเหมือนเดิม', bugColumn($bugId, 'expected'), 'free text is trimmed at both ends');
    assertSame(null, bugColumn($bugId, 'actual'), 'a blank clears the value');
    assertSame('low', bugColumn($bugId, 'severity'), 'fields left out are untouched');
});

test('a share-link guest sees the severity but none of the bug details, and can write neither', function (TestClient $_c): void {
    $p = bugShared();

    $bug = bugTaskIn($p['guest'], $p['projectId'], $p['bugId']);
    assertSame('critical', $bug['severity'], 'the severity stays visible on the board');
    assertFalse(array_key_exists('repro_steps', $bug), 'repro steps are not handed out');
    assertFalse(array_key_exists('expected', $bug), 'the expected result is not handed out');
    assertFalse(array_key_exists('actual', $bug), 'the actual result is not handed out');
    assertFalse(array_key_exists('environment', $bug), 'the environment is not handed out');

    foreach ([['severity' => 'high'], ['repro_steps' => 'ลองดู'], ['expected' => 'x'], ['actual' => 'x'], ['environment' => 'x']] as $field) {
        $res = $p['guest']->request('PUT', '/api/projects/tasks/' . $p['bugId'], $field);
        assertSame(403, $res['status'], 'guest PUT ' . array_key_first($field) . ' → ' . $res['body']);
    }
    assertSame('critical', bugColumn($p['bugId'], 'severity'), 'the guest stored nothing');
});

/* ── ส่วนของระบบ (REQ-S10) ── */

test('components are managed by admins; names ignore NBSP but not Thai tone marks', function (TestClient $_c): void {
    $pid = bugProject('ชื่อส่วนของระบบ');
    $f = bugFixture();

    $web = $f['owner']->post("/api/projects/{$pid}/components", ['name' => "\u{00A0}ลูกค้า\u{00A0}"]);
    assertSame(201, $web['status'], $web['body']);
    assertSame('ลูกค้า', $f['owner']->json($web)['name'], 'NBSP becomes a space and the ends are trimmed');

    assertSame(403, $f['member']->post("/api/projects/{$pid}/components", ['name' => 'API'])['status'], 'a member cannot add a definition');
    assertSame(422, $f['owner']->post("/api/projects/{$pid}/components", ['name' => ' ลูกค้า '])['status'], 'the same name is refused');
    assertSame(201, $f['owner']->post("/api/projects/{$pid}/components", ['name' => 'ลูกคา'])['status'], 'a missing tone mark is a different name');
    assertSame(422, $f['owner']->post("/api/projects/{$pid}/components", ['name' => str_repeat('ก', 61)])['status'], '61 characters are too many');
    assertSame(422, $f['owner']->post("/api/projects/{$pid}/components", ['name' => '   '])['status'], 'a blank name is refused');

    assertSame(403, $f['viewer']->post("/api/projects/{$pid}/components", ['name' => 'จอเดียว'])['status'], 'a viewer cannot add one');

    $foreign = $f['outsider']->post("/api/projects/{$pid}/components", ['name' => 'คนนอก']);
    $missing = $f['outsider']->post('/api/projects/999999999/components', ['name' => 'คนนอก']);
    assertSame(404, $foreign['status'], $foreign['body']);
    assertSame($foreign['body'], $missing['body'], 'a project the outsider cannot see looks like one that does not exist');
});

test('a task carries its components through the payload and the edit call replaces the set', function (TestClient $_c): void {
    $pid = bugProject('ส่วนของงาน');
    $f = bugFixture();
    $bugId = bugTaskId($f['owner'], $pid, ['title' => 'บั๊กมีส่วน', 'kind' => 'bug']);

    $webId = (int)($f['owner']->json($f['owner']->post("/api/projects/{$pid}/components", ['name' => 'เว็บ']))['id'] ?? 0);
    $appId = (int)($f['owner']->json($f['owner']->post("/api/projects/{$pid}/components", ['name' => 'แอป']))['id'] ?? 0);

    $payload = bugPayload($f['member'], $pid);
    $names = array_map(static fn(array $c): string => (string)$c['name'], $payload['components']);
    assertSame(['เว็บ', 'แอป'], $names, 'the definitions ride along with the board, in the order they were added');
    assertSame([], bugTaskIn($f['member'], $pid, $bugId)['component_ids'], 'a fresh task has no component yet');

    $res = $f['member']->request('PUT', "/api/projects/tasks/{$bugId}", ['component_ids' => [$webId, $appId]]);
    assertSame(200, $res['status'], $res['body']);
    assertSame([$webId, $appId], array_map('intval', bugTaskIn($f['member'], $pid, $bugId)['component_ids']), 'both components stick to the task');

    $res = $f['member']->request('PUT', "/api/projects/tasks/{$bugId}", ['component_ids' => [$appId]]);
    assertSame(200, $res['status'], $res['body']);
    assertSame([$appId], array_map('intval', bugTaskIn($f['member'], $pid, $bugId)['component_ids']), 'sending fewer replaces the whole set');

    assertSame(403, $f['viewer']->request('PUT', "/api/projects/tasks/{$bugId}", ['component_ids' => []])['status'], 'a viewer cannot change the set');
});

test('component ids of another project, deleted ones and junk answer like missing ones', function (TestClient $_c): void {
    $pid = bugProject('รหัสส่วนผิดที่');
    $f = bugFixture();
    $bugId = bugTaskId($f['owner'], $pid, ['title' => 'บั๊กตรวจรหัส', 'kind' => 'bug']);

    $foreignProject = bugProject('โปรเจคคู่ขนาน');
    $foreignId = (int)($f['owner']->json($f['owner']->post("/api/projects/{$foreignProject}/components", ['name' => 'ส่วนนอก']))['id'] ?? 0);

    $doomedId = (int)($f['owner']->json($f['owner']->post("/api/projects/{$pid}/components", ['name' => 'ส่วนที่จะลบ']))['id'] ?? 0);
    assertSame(200, $f['owner']->request('DELETE', '/api/projects/components/' . $doomedId, [])['status']);

    $foreign = $f['member']->request('PUT', "/api/projects/tasks/{$bugId}", ['component_ids' => [$foreignId]]);
    $deleted = $f['member']->request('PUT', "/api/projects/tasks/{$bugId}", ['component_ids' => [$doomedId]]);
    $junk = $f['member']->request('PUT', "/api/projects/tasks/{$bugId}", ['component_ids' => [$foreignId, 'zzz']]);
    $shape = $f['member']->request('PUT', "/api/projects/tasks/{$bugId}", ['component_ids' => 'เว็บ']);

    foreach ([$foreign, $deleted, $junk] as $res) {
        assertSame(404, $res['status'], $res['body']);
        assertSame($deleted['body'], $res['body'], 'every bad id answers the same');
    }
    assertSame(422, $shape['status'], 'a string instead of a list is a different complaint');
    assertSame([], bugTaskIn($f['member'], $pid, $bugId)['component_ids'], 'nothing was stored');
});

test('renaming a component keeps its tasks, deleting one detaches them by the database itself', function (TestClient $_c): void {
    $pid = bugProject('เปลี่ยนชื่อส่วน');
    $f = bugFixture();
    $bugId = bugTaskId($f['owner'], $pid, ['title' => 'บั๊กติดส่วน', 'kind' => 'bug']);

    $webId = (int)($f['owner']->json($f['owner']->post("/api/projects/{$pid}/components", ['name' => 'เว็บ']))['id'] ?? 0);
    assertSame(200, $f['member']->request('PUT', "/api/projects/tasks/{$bugId}", ['component_ids' => [$webId]])['status']);

    $rename = $f['owner']->request('PUT', '/api/projects/components/' . $webId, ['name' => 'เว็บไซต์']);
    assertSame(200, $rename['status'], $rename['body']);
    $bug = bugTaskIn($f['owner'], $pid, $bugId);
    assertSame([$webId], array_map('intval', $bug['component_ids']), 'the task keeps the same component');
    $components = bugPayload($f['owner'], $pid)['components'];
    assertSame('เว็บไซต์', $components[0]['name'] ?? null, 'under its new name');

    assertSame(422, $f['owner']->request('PUT', '/api/projects/components/' . $webId, ['name' => str_repeat('ก', 61)])['status']);
    $foreignRename = $f['outsider']->request('PUT', '/api/projects/components/' . $webId, ['name' => 'ยึด']);
    $missingRename = $f['outsider']->request('PUT', '/api/projects/components/999999999', ['name' => 'ยึด']);
    assertSame(404, $foreignRename['status']);
    assertSame($foreignRename['body'], $missingRename['body'], 'the id does not leak through rename either');

    assertSame(200, $f['owner']->request('DELETE', '/api/projects/components/' . $webId, [])['status']);
    assertSame([], bugTaskIn($f['owner'], $pid, $bugId)['component_ids'], 'the FK drops the link when the component goes');
    assertSame(0, (int)DB::run('SELECT COUNT(*) FROM project_task_components WHERE component_id = ?', [$webId])->fetchColumn());
});

test('a guest cannot manage components or stick one to a task', function (TestClient $_c): void {
    $p = bugShared();
    $f = bugFixture();

    assertSame(403, $p['guest']->post("/api/projects/{$p['projectId']}/components", ['name' => 'จากแขก'])['status']);
    $compId = (int)($f['owner']->json($f['owner']->post("/api/projects/{$p['projectId']}/components", ['name' => 'ส่วนของเจ้าของ']))['id'] ?? 0);
    assertSame(403, $p['guest']->request('PUT', '/api/projects/tasks/' . $p['bugId'], ['component_ids' => [$compId]])['status']);
    assertSame(200, $f['owner']->request('PUT', '/api/projects/tasks/' . $p['bugId'], ['component_ids' => [$compId]])['status'],
        'the owner can still manage the same task');

    // ส่วนของระบบไม่อยู่ในรายการที่ D-5 ให้แขกเห็น: ชื่อส่วนมักเป็นโครงสร้างภายในของระบบ
    $guestPayload = bugPayload($p['guest'], $p['projectId']);
    assertFalse(array_key_exists('components', $guestPayload), 'the guest payload has no component definitions');
    assertFalse(array_key_exists('component_ids', bugTaskIn($p['guest'], $p['projectId'], $p['bugId'])), 'nor the ids per task');
    assertSame([$compId], array_map('intval', bugTaskIn($f['owner'], $p['projectId'], $p['bugId'])['component_ids']),
        'the owner still sees them');
});

/* ── ลิงก์ภายนอก (REQ-S10) ── */

test('http and https links are kept, other schemes and hostless urls are refused', function (TestClient $_c): void {
    $pid = bugProject('รูปแบบลิงก์');
    $f = bugFixture();
    $bugId = bugTaskId($f['owner'], $pid, ['title' => 'บั๊กมีลิงก์', 'kind' => 'bug']);

    $res = bugAddLink($f['member'], $bugId, 'https://github.com/dayflow/dayflow/pull/12');
    assertSame(201, $res['status'], $res['body']);
    $links = $f['member']->json($res)['links'];
    assertSame(1, count($links), 'the response carries the whole list');
    assertSame('https://github.com/dayflow/dayflow/pull/12', $links[0]['url']);
    assertSame(null, $links[0]['label'], 'a label is optional');

    foreach ([
        'javascript:alert(1)',
        ' data:text/html;base64,PGI+aGk8L2I+',
        'http:/no-host',
        'ftp://example.com/file',
        '//example.com/without-scheme',
    ] as $bad) {
        $res = bugAddLink($f['member'], $bugId, $bad);
        assertSame(422, $res['status'], json_encode($bad) . ' → ' . $res['body']);
        assertStringContains('ลิงก์ต้องขึ้นต้นด้วย http:// หรือ https://', $res['body']);
    }
    assertSame(422, bugAddLink($f['member'], $bugId, 'https://ok.example', str_repeat('x', 121))['status'], 'a 121-character label is refused');
    assertSame(422, bugAddLink($f['member'], $bugId, 'https://' . str_repeat('a', 2010) . '.example')['status'], 'a 2,001-character url is refused');
    assertSame(1, (int)DB::run('SELECT COUNT(*) FROM project_task_links WHERE task_id = ?', [$bugId])->fetchColumn(), 'the refused ones stored nothing');
});

test('links ride with the board payload for the team and never for a guest', function (TestClient $_c): void {
    $p = bugShared();
    $f = bugFixture();

    assertSame(201, bugAddLink($f['owner'], $p['bugId'], 'https://docs.example/spec', 'สเปก')['status']);

    $payload = bugPayload($f['viewer'], $p['projectId']);
    assertSame('สเปก', $payload['links'][0]['label'] ?? null, 'a viewer sees the links');
    $link = $payload['links'][0];
    assertSame($p['bugId'], (int)$link['task_id'], 'the link names its task');

    $guestPayload = bugPayload($p['guest'], $p['projectId']);
    assertFalse(array_key_exists('links', $guestPayload), 'the guest payload has no links at all');

    assertSame(403, bugAddLink($p['guest'], $p['bugId'], 'https://example.com/from-guest')['status'], 'the guest cannot add');
    assertSame(403, $p['guest']->request('DELETE', "/api/projects/tasks/{$p['bugId']}/links/{$link['id']}", [])['status'], 'nor remove');
    assertSame(1, (int)DB::run('SELECT COUNT(*) FROM project_task_links WHERE task_id = ?', [$p['bugId']])->fetchColumn());

    // บรรทัดกิจกรรมของลิงก์เป็นบรรทัดลับ: แขกอ่านประวัติงานและ feed ได้ จึงต้องไม่เจอ URL หรือชื่อลิงก์ (D-5)
    // ลิงก์ที่ไม่ตั้งชื่อเคยโชว์ URL เปล่าในบรรทัดกิจกรรม นั่นคือรอยรั่วที่ผู้ตรวจอิสระเจอ
    assertSame(201, bugAddLink($f['owner'], $p['bugId'], 'https://secret.example/PR-999')['status']);
    $needles = ['https://secret.example/PR-999', 'https://docs.example/spec', 'สเปก'];
    $guestLines = array_merge(
        array_map(static fn(array $l): string => (string)($l['action'] ?? ''),
            $p['guest']->json($p['guest']->get("/api/projects/tasks/{$p['bugId']}/history"))['items'] ?? []),
        array_map(static fn(array $l): string => (string)($l['action'] ?? ''),
            bugPayload($p['guest'], $p['projectId'])['activities'] ?? [])
    );
    foreach ($needles as $needle) {
        foreach ($guestLines as $line) {
            assertTrue(!str_contains($line, $needle), "the guest never sees a link line anywhere — \"$line\"");
        }
    }
    $ownerHistory = $f['owner']->json($f['owner']->get("/api/projects/tasks/{$p['bugId']}/history"))['items'] ?? [];
    $ownerLines = implode("\n", array_map(static fn(array $l): string => (string)($l['action'] ?? ''), $ownerHistory));
    assertStringContains($needles[0], $ownerLines, 'the team still reads the unlabeled link line in the history');
    assertStringContains($needles[2], $ownerLines, 'and the labeled one by its label');
});

test('a link of another task looks like a missing one, and deleting the task takes its links', function (TestClient $_c): void {
    $pid = bugProject('ลิงก์ข้ามงาน');
    $f = bugFixture();
    $bugId = bugTaskId($f['owner'], $pid, ['title' => 'บั๊กลิงก์', 'kind' => 'bug']);

    assertSame(201, bugAddLink($f['owner'], $bugId, 'https://example.com/one')['status']);
    $linkId = bugPayload($f['owner'], $pid)['links'][0]['id'];

    $otherTask = bugTaskId($f['owner'], $pid, ['title' => 'งานที่สองของลิงก์']);

    $wrongTask = $f['member']->request('DELETE', "/api/projects/tasks/{$otherTask}/links/{$linkId}", []);
    $missing = $f['member']->request('DELETE', "/api/projects/tasks/{$bugId}/links/999999999", []);
    assertSame(404, $wrongTask['status'], $wrongTask['body']);
    assertSame($missing['body'], $wrongTask['body'], 'a link of another task answers like a missing one');

    assertSame(200, $f['owner']->request('DELETE', "/api/projects/tasks/{$bugId}/links/{$linkId}", [])['status']);
    assertSame([], bugPayload($f['owner'], $pid)['links'], 'the list comes back empty');
    assertSame(0, (int)DB::run('SELECT COUNT(*) FROM project_task_links WHERE id = ?', [$linkId])->fetchColumn());

    assertSame(201, bugAddLink($f['owner'], $bugId, 'https://example.com/two')['status']);
    assertSame(200, $f['owner']->request('DELETE', '/api/projects/tasks/' . $bugId, [])['status']);
    assertSame(0, (int)DB::run('SELECT COUNT(*) FROM project_task_links WHERE task_id = ?', [$bugId])->fetchColumn(),
        'deleting the task cascades to its links');
});

test('an outsider sees the same 404 whether the task, the component or the link exists', function (TestClient $_c): void {
    $pid = bugProject('คนนอกมองไม่เห็น');
    $f = bugFixture();
    $bugId = bugTaskId($f['owner'], $pid, ['title' => 'บั๊กซ่อน', 'kind' => 'bug']);

    assertSame(201, bugAddLink($f['owner'], $bugId, 'https://example.com/hidden')['status']);
    $linkId = bugPayload($f['owner'], $pid)['links'][0]['id'];
    $compId = (int)($f['owner']->json($f['owner']->post("/api/projects/{$pid}/components", ['name' => 'ซ่อน']))['id'] ?? 0);

    $outsiderLink = $f['outsider']->request('DELETE', "/api/projects/tasks/{$bugId}/links/{$linkId}", []);
    $outsiderComp = $f['outsider']->request('DELETE', '/api/projects/components/' . $compId, []);
    $missingTask = $f['outsider']->request('DELETE', "/api/projects/tasks/999999999/links/{$linkId}", []);
    $missingComp = $f['outsider']->request('DELETE', '/api/projects/components/999999999', []);

    assertSame(404, $outsiderLink['status']);
    assertSame(404, $outsiderComp['status']);
    assertSame($missingTask['body'], $outsiderLink['body'], 'the task id does not leak');
    assertSame($missingComp['body'], $outsiderComp['body'], 'the component id does not leak');
});
