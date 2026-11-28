<?php
// =====================================================
// tests/integration/project_marketing_test.php
//
// โปรเจกต์การตลาด (P2): ช่องทาง วันนัดโพสต์ การอนุมัติโพสต์ และแคมเปญ
// REQ-M1 (ช่องทาง) REQ-M3 (วันนัด) REQ-M6 (อนุมัติ) REQ-M4 (แคมเปญ)
// และกันเข้า "โพสต์แล้ว" ก่อนอนุมัติ (Q-3) ตลอดจนสิ่งที่แขกมองเห็น (D-5)
// ทุก test สร้างโปรเจกต์ใหม่ของตัวเอง ผลของ test ก่อนหน้าไหลไปทับไม่ได้
// =====================================================

declare(strict_types=1);

require_once ROOT . '/config/database.php';

/**
 * ผู้ใช้ของชุดนี้ (เจ้าของ สมาชิก ผู้ดู คนนอก) สร้างครั้งเดียวต่อการรัน
 *
 * @return array<string, mixed>
 */
function mktFixture(): array
{
    static $f = null;
    if ($f !== null) return $f;

    $make = static function (string $role): array {
        $username = 'mkt_' . $role . '_' . TEST_RUN_ID;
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
 * สร้างโปรเจกต์ประเภทใดก็ได้พร้อมสมาชิกและผู้ดู แล้วคืนรหัส
 *
 * @throws RuntimeException เมื่อสร้างไม่สำเร็จ
 */
function mktProject(string $type, string $label): int
{
    $f = mktFixture();
    $res = $f['owner']->post('/api/projects', ['name' => $label . ' ' . TEST_RUN_ID, 'type' => $type]);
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
 * payload ของรายการงานที่คนหนึ่งเห็น
 *
 * @return array<string, mixed>
 */
function mktPayload(TestClient $client, int $projectId): array
{
    return $client->json($client->get("/api/projects/{$projectId}/tasks"));
}

/**
 * งานหนึ่งงานจาก payload ของรายการงาน
 *
 * @return array<string, mixed>
 */
function mktTaskIn(TestClient $client, int $projectId, int $taskId): array
{
    $found = array_values(array_filter(
        mktPayload($client, $projectId)['tasks'],
        static fn(array $t): bool => (int)$t['id'] === $taskId
    ));
    return $found[0] ?? [];
}

/**
 * สร้างโพสต์ผ่าน API แล้วคืนรหัส
 *
 * @param array<string, mixed> $body ข้อมูลงาน
 * @throws RuntimeException เมื่อสร้างไม่สำเร็จ
 */
function mktTaskId(TestClient $client, int $projectId, array $body = []): int
{
    $res = $client->post("/api/projects/{$projectId}/tasks", $body + ['title' => 'โพสต์ทดสอบ']);
    if ($res['status'] !== 201) {
        throw new RuntimeException('task create failed: ' . $res['body']);
    }
    return (int)($client->json($res)['id'] ?? 0);
}

/**
 * เปิดลิงก์แชร์ Editor ให้โปรเจกต์ แล้วคืน client ของแขก
 *
 * @return array<string, mixed> {token, client}
 */
function mktGuest(TestClient $owner, int $projectId): array
{
    $share = $owner->json($owner->post("/api/projects/{$projectId}/share", ['share_role' => 'Editor']));
    $guest = new TestClient(TEST_BASE_URL);
    $guest->get('/project/shared/' . ($share['share_token'] ?? ''));
    $guest->get('/projects');
    return ['token' => $share['share_token'] ?? '', 'client' => $guest];
}

/* ── ช่องทาง (REQ-M1) ── */

test('marketing projects get seven default channels and other types get none', function (TestClient $_c): void {
    $mkt = mktProject('marketing', 'ช่องทางตั้งต้น');
    $gen = mktProject('general', 'ทั่วไปไม่มีช่องทาง');
    $f = mktFixture();

    $names = array_column(mktPayload($f['owner'], $mkt)['channels'], 'name');
    assertSame(['Facebook', 'Instagram', 'TikTok', 'LINE OA', 'YouTube', 'เว็บไซต์', 'อีเมล'], $names, 'in the mockup order');

    $guest = mktGuest($f['owner'], $mkt);
    assertSame(['Facebook', 'Instagram', 'TikTok', 'LINE OA', 'YouTube', 'เว็บไซต์', 'อีเมล'],
        array_column(mktPayload($guest['client'], $mkt)['channels'], 'name'), 'a guest sees the channel names');

    assertSame([], mktPayload($f['owner'], $gen)['channels'], 'a general project has no channels');
});

test('channels are managed by admins; names ignore NBSP but not Thai tone marks', function (TestClient $_c): void {
    $pid = mktProject('marketing', 'จัดการช่องทาง');
    $f = mktFixture();

    $made = $f['owner']->post("/api/projects/{$pid}/channels", ['name' => "\u{00A0}โซเชียล\u{00A0}"]);
    assertSame(201, $made['status'], $made['body']);
    assertSame('โซเชียล', $f['owner']->json($made)['name'], 'NBSP becomes a space and the ends are trimmed');

    assertSame(403, $f['member']->post("/api/projects/{$pid}/channels", ['name' => 'โซเชียล 2'])['status'], 'a member cannot add');
    assertSame(422, $f['owner']->post("/api/projects/{$pid}/channels", ['name' => 'โซเชียล'])['status'], 'the same name is refused');
    // สมช้าย ≠ สมชาย: ชื่อที่ต่างแค่วรรณยุกต์เป็นคนละช่องทาง (กฎใน CLAUDE.md)
    assertSame(201, $f['owner']->post("/api/projects/{$pid}/channels", ['name' => 'สมช้าย'])['status'], 'a name that differs by a tone mark is a different name');
    assertSame(422, $f['owner']->post("/api/projects/{$pid}/channels", ['name' => str_repeat('ก', 61)])['status'], '61 characters are too many');
    assertSame(422, $f['owner']->post("/api/projects/{$pid}/channels", ['name' => '   '])['status'], 'a blank name is refused');
});

test('channel ids of another project and deleted ones answer like missing ones', function (TestClient $_c): void {
    $pid = mktProject('marketing', 'รหัสช่องทางผิดที่');
    $f = mktFixture();

    $foreign = mktProject('marketing', 'โปรเจกต์คู่ขนาน');
    $foreignId = (int)(mktPayload($f['owner'], $foreign)['channels'][0]['id'] ?? 0);
    $doomedId = (int)(mktPayload($f['owner'], $pid)['channels'][0]['id'] ?? 0);
    assertSame(200, $f['owner']->request('DELETE', '/api/projects/channels/' . $doomedId, [])['status']);

    // คนนอกมองไม่เห็นทั้งสองโปรเจกต์: id ข้ามโปรเจกต์/ถูกลบ/ไม่มีจริง ตอบ 404 เดียวกัน
    $foreignRes = $f['outsider']->request('PUT', '/api/projects/channels/' . $foreignId, ['name' => 'ยึด']);
    $deletedRes = $f['outsider']->request('PUT', '/api/projects/channels/' . $doomedId, ['name' => 'ยึด']);
    $missingRes = $f['outsider']->request('PUT', '/api/projects/channels/999999999', ['name' => 'ยึด']);
    foreach ([$foreignRes, $deletedRes, $missingRes] as $res) {
        assertSame(404, $res['status'], $res['body']);
        assertSame($deletedRes['body'], $res['body'], 'every bad id answers the same');
    }

    // สมาชิกของโปรเจกต์จริงโดนประตูบทบาทก่อน (จัดการช่องทาง = ผู้ดูแลขึ้นไป)
    assertSame(403, $f['member']->request('PUT', '/api/projects/channels/' . $foreignId, ['name' => 'ยึด'])['status']);
});

test('a post carries its channels through the payload and the edit call replaces the set', function (TestClient $_c): void {
    $pid = mktProject('marketing', 'ช่องทางของโพสต์');
    $f = mktFixture();
    $channels = mktPayload($f['owner'], $pid)['channels'];
    $fb = (int)$channels[0]['id'];
    $ig = (int)$channels[1]['id'];
    $taskId = mktTaskId($f['owner'], $pid);

    assertSame([], mktTaskIn($f['member'], $pid, $taskId)['channel_ids'], 'a fresh post has no channel');

    $res = $f['member']->request('PUT', "/api/projects/tasks/{$taskId}", ['channel_ids' => [$fb, $ig]]);
    assertSame(200, $res['status'], $res['body']);
    assertSame([$fb, $ig], array_map('intval', mktTaskIn($f['member'], $pid, $taskId)['channel_ids']), 'both stick');

    $res = $f['member']->request('PUT', "/api/projects/tasks/{$taskId}", ['channel_ids' => [$ig]]);
    assertSame(200, $res['status'], $res['body']);
    assertSame([$ig], array_map('intval', mktTaskIn($f['member'], $pid, $taskId)['channel_ids']), 'sending fewer replaces the set');

    $badIds = $f['member']->request('PUT', "/api/projects/tasks/{$taskId}", ['channel_ids' => [$fb, 999999999]]);
    $badShape = $f['member']->request('PUT', "/api/projects/tasks/{$taskId}", ['channel_ids' => 'Facebook']);
    assertSame(404, $badIds['status'], $badIds['body']);
    assertSame(422, $badShape['status'], $badShape['body']);
    assertSame([$ig], array_map('intval', mktTaskIn($f['member'], $pid, $taskId)['channel_ids']), 'the refused ones stored nothing');

    // ลบช่องทางแล้วโพสต์หลุดจากช่องทางตาม FK
    assertSame(200, $f['owner']->request('DELETE', '/api/projects/channels/' . $ig, [])['status']);
    assertSame([], mktTaskIn($f['owner'], $pid, $taskId)['channel_ids'], 'the FK drops the link when the channel goes');
});

test('a guest of the edit link can set channels and the schedule but not the campaign', function (TestClient $_c): void {
    $pid = mktProject('marketing', 'แขกแก้โพสต์');
    $f = mktFixture();
    $taskId = mktTaskId($f['owner'], $pid);
    $fb = (int)(mktPayload($f['owner'], $pid)['channels'][0]['id'] ?? 0);
    $guest = mktGuest($f['owner'], $pid);

    $res = $guest['client']->request('PUT', "/api/projects/tasks/{$taskId}", ['channel_ids' => [$fb], 'scheduled_at' => '2026-12-05 10:00']);
    assertSame(200, $res['status'], $res['body'], 'editing the post itself is what the edit link allows');
    $guestTask = mktTaskIn($guest['client'], $pid, $taskId);
    assertSame([$fb], array_map('intval', $guestTask['channel_ids']));
    assertSame('2026-12-05 10:00:00', substr((string)$guestTask['scheduled_at'], 0, 19), 'the schedule rides along');

    $res = $guest['client']->request('PUT', "/api/projects/tasks/{$taskId}", ['campaign_id' => null]);
    assertSame(403, $res['status'], $res['body']);
    $res = $guest['client']->post("/api/projects/tasks/{$taskId}/approval", ['action' => 'submit']);
    assertSame(403, $res['status'], $res['body']);
});

/* ── วันนัดโพสต์ (REQ-M3) ── */

test('the schedule takes a datetime or a blank and refuses other shapes', function (TestClient $_c): void {
    $pid = mktProject('marketing', 'วันนัดโพสต์');
    $f = mktFixture();
    $taskId = mktTaskId($f['owner'], $pid);
    $put = fn(mixed $value): array => $f['member']->request('PUT', "/api/projects/tasks/{$taskId}", ['scheduled_at' => $value]);

    assertSame(200, $put('2026-12-01T09:30')['status'], 'datetime-local sends a T between date and time');
    assertSame('2026-12-01 09:30:00', substr((string)mktTaskIn($f['owner'], $pid, $taskId)['scheduled_at'], 0, 19));

    assertSame(200, $put('')['status'], 'a blank clears the schedule');
    assertSame(null, mktTaskIn($f['owner'], $pid, $taskId)['scheduled_at'], 'the unscheduled list picks it up (EDGE-M1)');

    foreach (['พรุ่งนี้', '2026-13-01 09:30', '2026-12-01 99:99', ['2026-12-01'], 20261201] as $bad) {
        assertSame(422, $put($bad)['status'], 'schedule ' . json_encode($bad) . ' → ' . json_encode($bad));
    }
    assertSame(null, mktTaskIn($f['owner'], $pid, $taskId)['scheduled_at'], 'the refused ones stored nothing');
});

/* ── การอนุมัติ (REQ-M6, Q-3) ── */

test('the approval flow runs submit, approve and the post then reaches the last stage', function (TestClient $_c): void {
    $pid = mktProject('marketing', 'flow อนุมัติ');
    $f = mktFixture();
    $taskId = mktTaskId($f['owner'], $pid);
    $done = 0;
    foreach (mktPayload($f['owner'], $pid)['columns'] as $column) {
        if ($column['grp'] === 'done') $done = (int)$column['id'];
    }

    $res = $f['member']->post("/api/projects/tasks/{$taskId}/approval", ['action' => 'submit']);
    assertSame(200, $res['status'], $res['body']);
    assertSame('pending', mktTaskIn($f['owner'], $pid, $taskId)['approval_state']);

    $again = $f['member']->post("/api/projects/tasks/{$taskId}/approval", ['action' => 'submit']);
    assertSame(422, $again['status'], $again['body'], 'submitting twice says it is already pending');

    $res = $f['owner']->post("/api/projects/tasks/{$taskId}/approval", ['action' => 'approve']);
    assertSame(200, $res['status'], $res['body']);
    assertSame('approved', mktTaskIn($f['owner'], $pid, $taskId)['approval_state']);

    $res = $f['member']->request('PUT', "/api/projects/tasks/{$taskId}", ['column_id' => $done]);
    assertSame(200, $res['status'], $res['body'], 'an approved post reaches the last stage');
});

test('a member cannot approve or ask for changes; the admin gate stops both', function (TestClient $_c): void {
    $pid = mktProject('marketing', 'สิทธิ์อนุมัติ');
    $f = mktFixture();
    $taskId = mktTaskId($f['owner'], $pid);

    assertSame(200, $f['member']->post("/api/projects/tasks/{$taskId}/approval", ['action' => 'submit'])['status']);
    assertSame(403, $f['member']->post("/api/projects/tasks/{$taskId}/approval", ['action' => 'approve'])['status'], 'a member cannot approve');
    assertSame(403, $f['member']->post("/api/projects/tasks/{$taskId}/approval", ['action' => 'changes', 'note' => 'แก้หน่อย'])['status']);
    assertSame(403, $f['viewer']->post("/api/projects/tasks/{$taskId}/approval", ['action' => 'submit'])['status']);

    $noNote = $f['owner']->post("/api/projects/tasks/{$taskId}/approval", ['action' => 'changes']);
    assertSame(422, $noNote['status'], $noNote['body'], 'asking for changes without a reason is refused');
    assertSame('pending', mktTaskIn($f['owner'], $pid, $taskId)['approval_state'], 'nothing changed');
});

test('asking for changes moves the post back to the draft stage and hides the reason from guests', function (TestClient $_c): void {
    $pid = mktProject('marketing', 'ขอแก้โพสต์');
    $f = mktFixture();
    $taskId = mktTaskId($f['owner'], $pid);
    $payload = mktPayload($f['owner'], $pid);
    $draft = 0;
    $review = 0;
    foreach ($payload['columns'] as $column) {
        if ($column['name'] === 'ร่าง') $draft = (int)$column['id'];
        if ($column['name'] === 'รอตรวจ') $review = (int)$column['id'];
    }
    assertTrue($draft > 0 && $review > 0, 'the marketing defaults include ร่าง and รอตรวจ');
    assertSame(200, $f['owner']->request('PUT', "/api/projects/tasks/{$taskId}", ['column_id' => $review])['status']);

    assertSame(200, $f['member']->post("/api/projects/tasks/{$taskId}/approval", ['action' => 'submit'])['status']);
    $res = $f['owner']->post("/api/projects/tasks/{$taskId}/approval", ['action' => 'changes', 'note' => " เพิ่มเงื่อนไขโปร\u{00A0}"]);
    assertSame(200, $res['status'], $res['body']);
    assertTrue((bool)($res['body'] !== '' ? json_decode($res['body'], true)['moved'] ?? false : false), 'the post moved back');
    $task = mktTaskIn($f['owner'], $pid, $taskId);
    assertSame('changes_requested', $task['approval_state']);
    assertSame($draft, (int)$task['column_id'], 'back at the draft stage');
    assertSame('เพิ่มเงื่อนไขโปร', $task['approval_note'], 'the note is trimmed');

    $guest = mktGuest($f['owner'], $pid);
    $guestTask = mktTaskIn($guest['client'], $pid, $taskId);
    assertFalse(array_key_exists('approval_note', $guestTask), 'the reason never reaches a guest');
    assertFalse(array_key_exists('approval_by', $guestTask), 'nor who asked');

    $history = $guest['client']->json($guest['client']->get("/api/projects/tasks/{$taskId}/history"))['items'] ?? [];
    foreach ($history as $line) {
        assertTrue(!str_contains((string)($line['action'] ?? ''), 'เพิ่มเงื่อนไขโปร'), 'the reason never leaks through the history');
    }
});

test('only a marketing project can use the approval endpoint', function (TestClient $_c): void {
    $gen = mktProject('general', 'ทั่วไปไม่มีอนุมัติ');
    $f = mktFixture();
    $taskId = mktTaskId($f['owner'], $gen);
    $res = $f['owner']->post("/api/projects/tasks/{$taskId}/approval", ['action' => 'submit']);
    assertSame(422, $res['status'], $res['body']);
});

/* ── กันเข้า "โพสต์แล้ว" ก่อนอนุมัติ (Q-3) ── */

test('an unapproved post cannot enter the done group, by column change or by board drag', function (TestClient $_c): void {
    $pid = mktProject('marketing', 'กันเข้าโพสต์แล้ว');
    $f = mktFixture();
    $taskId = mktTaskId($f['owner'], $pid);
    $payload = mktPayload($f['owner'], $pid);
    $done = 0;
    $todo = 0;
    foreach ($payload['columns'] as $column) {
        if ($column['grp'] === 'done') $done = (int)$column['id'];
        if ($column['grp'] === 'todo') $todo = (int)$column['id'];
    }

    $byColumn = $f['member']->request('PUT', "/api/projects/tasks/{$taskId}", ['column_id' => $done]);
    assertSame(422, $byColumn['status'], $byColumn['body']);
    assertStringContains('ต้องได้รับอนุมัติก่อน', $byColumn['body']);
    $task = mktTaskIn($f['owner'], $pid, $taskId);
    assertSame($todo, (int)$task['column_id'], 'the post stayed where it was');

    $byDrag = $f['member']->post("/api/projects/tasks/reorder", [
        'project_id' => $pid,
        'items' => [['id' => $taskId, 'column_id' => $done, 'position' => 0]],
    ]);
    assertSame(422, $byDrag['status'], $byDrag['body'], 'dragging into the last stage is refused the same way');
    assertSame($todo, (int)mktTaskIn($f['owner'], $pid, $taskId)['column_id'], 'the refused drag moved nothing');

    assertSame(200, $f['member']->post("/api/projects/tasks/{$taskId}/approval", ['action' => 'submit'])['status']);
    assertSame(200, $f['owner']->post("/api/projects/tasks/{$taskId}/approval", ['action' => 'approve'])['status']);
    assertSame(200, $f['member']->request('PUT', "/api/projects/tasks/{$taskId}", ['column_id' => $done])['status'], 'approved ones pass');
});

test('software tasks keep reaching the done group without any approval', function (TestClient $_c): void {
    $sw = mktProject('software', 'ซอฟต์แวร์ไม่มีอนุมัติ');
    $f = mktFixture();
    $taskId = mktTaskId($f['owner'], $sw);
    $done = 0;
    foreach (mktPayload($f['owner'], $sw)['columns'] as $column) {
        if ($column['grp'] === 'done') $done = (int)$column['id'];
    }
    $res = $f['member']->request('PUT', "/api/projects/tasks/{$taskId}", ['column_id' => $done]);
    assertSame(200, $res['status'], $res['body'], 'the gate belongs to marketing projects only');
});

/* ── แคมเปญ (REQ-M4) ── */

test('campaign money is parsed with commas, rounded half-up and refused beyond the column', function (TestClient $_c): void {
    $pid = mktProject('marketing', 'เงินแคมเปญ');
    $f = mktFixture();

    $res = $f['owner']->post("/api/projects/{$pid}/campaigns", [
        'name' => 'แคมเปญทดสอบ', 'budget' => '1,500', 'spent' => '333.444', 'metric' => 'sales',
        'results' => ['seen' => 100, 'clicks' => '5', 'leads' => 0, 'sales' => '999.99'],
    ]);
    assertSame(201, $res['status'], $res['body']);
    $made = $f['owner']->json($res)['campaigns'][0];
    assertSame('1500.00', $made['budget'], 'a comma is a thousand separator');
    assertSame('333.44', $made['spent'], 'half-up at two decimals');
    assertSame('999.99', $made['sales']);
    assertSame(100, $made['seen']);
    assertSame(5, $made['clicks']);
    assertSame(0, $made['post_count'], 'no post is bound yet');

    foreach (['-1', 'หกบาท', '1234567890123.45'] as $bad) {
        $res = $f['owner']->post("/api/projects/{$pid}/campaigns", ['name' => 'เกิน', 'budget' => $bad]);
        assertSame(422, $res['status'], 'budget ' . json_encode($bad) . ' → ' . $res['body']);
    }
    $badMetric = $f['owner']->post("/api/projects/{$pid}/campaigns", ['name' => 'ชนิดผลแปลก', 'metric' => 'views']);
    assertSame(422, $badMetric['status'], $badMetric['body']);
    $badResults = $f['owner']->post("/api/projects/{$pid}/campaigns", ['name' => 'ผลติดลบ', 'results' => ['seen' => -1]]);
    assertSame(422, $badResults['status'], $badResults['body']);
    $noName = $f['owner']->post("/api/projects/{$pid}/campaigns", ['name' => '   ']);
    assertSame(422, $noName['status'], $noName['body']);
});

test('a campaign is managed by admins, read by everyone in the project and hidden from guests', function (TestClient $_c): void {
    $pid = mktProject('marketing', 'สิทธิ์แคมเปญ');
    $f = mktFixture();
    $res = $f['owner']->post("/api/projects/{$pid}/campaigns", ['name' => 'เดือนหน้า']);
    $campId = (int)($f['owner']->json($res)['id'] ?? 0);

    assertSame(403, $f['member']->post("/api/projects/{$pid}/campaigns", ['name' => 'ของสมาชิก'])['status']);
    assertSame(403, $f['viewer']->request('PUT', "/api/projects/campaigns/{$campId}", ['name' => 'ยึด'])['status']);

    $guest = mktGuest($f['owner'], $pid);
    $guestPayload = mktPayload($guest['client'], $pid);
    assertFalse(array_key_exists('campaigns', $guestPayload), 'the guest payload has no campaigns at all');
    assertSame(404, $guest['client']->request('PUT', "/api/projects/campaigns/{$campId}", ['name' => 'ยึด'])['status'],
        'a guest cannot see the campaign, so it looks missing');

    assertSame('เดือนหน้า', mktPayload($f['member'], $pid)['campaigns'][0]['name'] ?? null, 'the team reads it from the board payload');
});

test('updating a campaign writes only the sent keys and deleting one unbinds its posts', function (TestClient $_c): void {
    $pid = mktProject('marketing', 'แก้แคมเปญ');
    $f = mktFixture();
    $res = $f['owner']->post("/api/projects/{$pid}/campaigns", [
        'name' => 'เดิม', 'budget' => '1000', 'metric' => 'clicks', 'results' => ['seen' => 1, 'clicks' => 2, 'leads' => 3, 'sales' => '4'],
    ]);
    $campId = (int)($f['owner']->json($res)['id'] ?? 0);
    $taskId = mktTaskId($f['owner'], $pid);
    assertSame(200, $f['owner']->request('PUT', "/api/projects/tasks/{$taskId}", ['campaign_id' => $campId])['status']);

    assertSame(200, $f['owner']->request('PUT', "/api/projects/campaigns/{$campId}", ['spent' => '250.5'])['status']);
    $after = mktPayload($f['owner'], $pid)['campaigns'][0];
    assertSame('250.50', $after['spent'], 'the new money is in');
    assertSame('1000.00', $after['budget'], 'the untouched keys stay');
    assertSame('clicks', $after['metric'], 'and so does the metric');

    $foreign = mktProject('marketing', 'โปรเจกต์คู่ขนานแคมเปญ');
    $foreignCamp = (int)($f['owner']->json($f['owner']->post("/api/projects/{$foreign}/campaigns", ['name' => 'นอก']))['id'] ?? 0);
    $bindForeign = $f['owner']->request('PUT', "/api/projects/tasks/{$taskId}", ['campaign_id' => $foreignCamp]);
    $bindMissing = $f['owner']->request('PUT', "/api/projects/tasks/{$taskId}", ['campaign_id' => 999999999]);
    assertSame(404, $bindForeign['status'], $bindForeign['body']);
    assertSame($bindMissing['body'], $bindForeign['body'], 'a foreign campaign looks like a missing one');

    assertSame(200, $f['owner']->request('DELETE', "/api/projects/campaigns/{$campId}", [])['status']);
    assertSame(null, mktTaskIn($f['owner'], $pid, $taskId)['campaign_id'], 'the FK unbinds the post');
    assertSame([], mktPayload($f['owner'], $pid)['campaigns'], 'the list comes back empty');
});
