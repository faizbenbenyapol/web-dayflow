<?php
// =====================================================
// tests/integration/safe_test.php
//
// ตู้เซฟ (safe): ตั้งค่า/ปลดล็อก/กู้คืน/รายการที่เข้ารหัส และเพดานการเดา
// ทุกกรณีใช้บัญชีใหม่ของรอบนี้ เพื่อไม่ให้สถานะ lock ข้ามกันระหว่างกรณี
// =====================================================

declare(strict_types=1);

require_once ROOT . '/config/database.php';

function safeClient(string $label): TestClient
{
    $client = new TestClient(TEST_BASE_URL);
    $client->login('safe_' . $label . '_' . TEST_RUN_ID, 'TestPass123!');
    return $client;
}

function safeUserId(string $username): int
{
    $id = DB::run('SELECT id FROM users WHERE username = ?', [$username])->fetchColumn();
    if ($id === false) throw new TestFailure('ไม่พบบัญชีทดสอบ ' . $username);
    return (int)$id;
}

/**
 * ตั้งตู้เซฟของบัญชีนี้และยืนยันว่าเปิดตู้ให้ทันที
 */
function safeSetup(TestClient $client, string $pin = '123456', string $question = 'สัตว์เลี้ยงตัวแรกชื่ออะไร', string $answer = 'My Cat', ?string $hint = 'เริ่มด้วย M'): array
{
    $response = $client->post('/api/safe/setup', [
        'pin'         => $pin,
        'pin_confirm' => $pin,
        'question'    => $question,
        'answer'      => $answer,
        'hint'        => $hint,
    ]);
    assertSame(201, $response['status'], 'setup should succeed: ' . substr($response['body'], 0, 300));

    $data = $client->json($response);
    assertSame(true, $data['setup'] ?? null, 'setup response should report setup:true');
    assertSame(true, $data['unlocked'] ?? null, 'setup should unlock immediately');
    return $data;
}

/**
 * เพิ่มรายการหนึ่งรายการแล้วคืน id
 */
function safeCreateItem(TestClient $client, string $name, string $secret, string $username = 'user@example.test'): int
{
    $response = $client->post('/api/safe/items', [
        'name'     => $name,
        'kind'     => 'password',
        'username' => $username,
        'secret'   => $secret,
        'url'      => 'https://example.test/login',
        'note'     => 'note for ' . $name,
    ]);
    assertSame(201, $response['status'], 'create item failed: ' . substr($response['body'], 0, 300));

    $id = (int)($client->json($response)['id'] ?? 0);
    assertTrue($id > 0, 'create item should return its id');
    return $id;
}

// =====================================================
// 1. ตั้งตู้ → ปลดล็อก → เพิ่ม/อ่านรายการ (ไม่มีความลับในรายการ)
// =====================================================

test('safe: setup unlocks, items round-trip and the list hides the secret', function (TestClient $_c): void {
    $client = safeClient('roundtrip');
    $secret = 'S3cret-' . TEST_RUN_ID;

    safeSetup($client);

    $status = $client->json($client->get('/api/safe/status'));
    assertSame(true, $status['setup'] ?? null);
    assertSame(true, $status['unlocked'] ?? null);
    assertTrue(is_int($status['seconds_left'] ?? null) && $status['seconds_left'] > 0, 'seconds_left should be set');

    $id = safeCreateItem($client, 'GitHub ' . TEST_RUN_ID, $secret, 'octocat-' . TEST_RUN_ID);

    $list = $client->get('/api/safe/items');
    assertSame(200, $list['status']);
    $items = $client->json($list)['items'] ?? [];
    assertSame(1, count($items), 'one item was created');
    assertSame('GitHub ' . TEST_RUN_ID, $items[0]['name'] ?? null);
    assertSame('octocat-' . TEST_RUN_ID, $items[0]['username'] ?? null);
    assertArrayNotHasKey('secret', $items[0], 'the list must not carry secrets');
    assertFalse(str_contains($list['body'], $secret), 'the secret must not appear in the list response');

    $got = $client->json($client->get('/api/safe/items/' . $id . '/secret'));
    assertSame($secret, $got['secret'] ?? null);
});

// =====================================================
// 2. ฐานข้อมูลเก็บเฉพาะข้อมูลที่เข้ารหัสแล้ว
// =====================================================

test('safe: secrets, usernames and the PIN are nowhere in the stored bytes', function (TestClient $_c): void {
    $client  = safeClient('atrest');
    $pin     = '481516';
    $secret  = 'atrest-secret-' . TEST_RUN_ID;
    $account = 'atrest-user-' . TEST_RUN_ID;

    safeSetup($client, $pin);
    safeCreateItem($client, 'At rest ' . TEST_RUN_ID, $secret, $account);

    $userId = safeUserId('safe_atrest_' . TEST_RUN_ID);
    $payload = (string)DB::run(
        'SELECT payload FROM safe_items WHERE user_id = ? AND name = ?',
        [$userId, 'At rest ' . TEST_RUN_ID]
    )->fetchColumn();
    $settings = DB::run('SELECT pin_salt, pin_wrap, answer_salt, answer_wrap FROM safe_settings WHERE user_id = ?', [$userId])->fetch();
    assertTrue(is_array($settings), 'safe_settings row should exist');

    $bytes = $payload . $settings['pin_salt'] . $settings['pin_wrap']
        . $settings['answer_salt'] . $settings['answer_wrap'];

    assertFalse(str_contains($bytes, $secret), 'the secret must not be stored in plaintext');
    assertFalse(str_contains($bytes, $account), 'the username must not be stored in plaintext');
    assertFalse(str_contains($bytes, $pin), 'the PIN must not be stored in plaintext');
});

// =====================================================
// 3. เพดานการเดา PIN (นับในฐานข้อมูล) และปลดล็อกหลังพ้นเวลา
// =====================================================

test('safe: five wrong PINs lock the safe even for the right PIN', function (TestClient $_c): void {
    $client = safeClient('pinlimit');
    $pin    = '246810';
    safeSetup($client, $pin);
    safeCreateItem($client, 'Item ' . TEST_RUN_ID, 'pin-limit-secret');

    assertSame(200, $client->post('/api/safe/lock', [])['status']);

    $locked = $client->get('/api/safe/items');
    assertSame(423, $locked['status'], 'items need an unlocked safe');
    $lockedBody = $client->json($locked);
    assertSame(true, $lockedBody['locked'] ?? null);
    assertSame('ตู้เซฟล็อกอยู่', $lockedBody['error'] ?? null);

    $first = $client->post('/api/safe/unlock', ['pin' => '000000']);
    assertSame(422, $first['status']);
    assertSame(4, $client->json($first)['attempts_left'] ?? null, 'first wrong PIN leaves four tries');

    $last = $first;
    for ($i = 0; $i < 4; $i++) {
        $last = $client->post('/api/safe/unlock', ['pin' => '000000']);
    }
    assertSame(429, $last['status'], 'the fifth wrong PIN locks the safe');

    $rightWhileLocked = $client->post('/api/safe/unlock', ['pin' => $pin]);
    assertSame(429, $rightWhileLocked['status'], 'the right PIN is refused while locked');

    $userId = safeUserId('safe_pinlimit_' . TEST_RUN_ID);
    DB::run('UPDATE safe_settings SET pin_locked_until = NOW() - INTERVAL 1 SECOND WHERE user_id = ?', [$userId]);

    assertSame(200, $client->post('/api/safe/unlock', ['pin' => $pin])['status'], 'once the lock expires the PIN works');
    assertSame(200, $client->get('/api/safe/items')['status']);
});

// =====================================================
// 4. กู้คืนด้วยคำตอบ: ตัวพิมพ์/ช่องว่าง/NBSP ต่างกันได้ และ PIN ใหม่ใช้ได้
// =====================================================

test('safe: recovery accepts NBSP and case changes, then rewraps the same data key', function (TestClient $_c): void {
    $client = safeClient('recover');
    $secret = 'recover-secret-' . TEST_RUN_ID;

    safeSetup($client, '111111', 'ชื่อเล่นวัยเด็ก', 'My Cat');
    $id = safeCreateItem($client, 'Recover ' . TEST_RUN_ID, $secret);

    $check = $client->post('/api/safe/recover/check', ['answer' => "  MY\u{00A0}\u{00A0}  Cat  "]);
    assertSame(200, $check['status'], 'case, extra spaces and NBSP must normalise to the saved answer');

    $newPin = $client->post('/api/safe/recover/pin', ['pin' => '222222', 'pin_confirm' => '222222']);
    assertSame(200, $newPin['status'], 'a new PIN should be accepted after a correct answer');

    // ตั้ง PIN ใหม่แล้วตู้ยังเปิดอยู่ แต่ล็อกก่อนเพื่อทดสอบ PIN เก่า/ใหม่
    assertSame(200, $client->post('/api/safe/lock', [])['status']);
    assertSame(422, $client->post('/api/safe/unlock', ['pin' => '111111'])['status'], 'the old PIN must fail');
    assertSame(200, $client->post('/api/safe/unlock', ['pin' => '222222'])['status'], 'the new PIN opens the safe');

    $got = $client->json($client->get('/api/safe/items/' . $id . '/secret'));
    assertSame($secret, $got['secret'] ?? null, 'items are untouched by changing the PIN');
});

// =====================================================
// 5. เพดานการเดาคำตอบ
// =====================================================

test('safe: five wrong answers lock recovery for an hour', function (TestClient $_c): void {
    $client = safeClient('answerlimit');
    safeSetup($client, '135790', 'คำถาม', 'right answer');

    $first = $client->post('/api/safe/recover/check', ['answer' => 'wrong']);
    assertSame(422, $first['status']);
    assertSame(4, $client->json($first)['attempts_left'] ?? null);

    $last = $first;
    for ($i = 0; $i < 4; $i++) {
        $last = $client->post('/api/safe/recover/check', ['answer' => 'wrong']);
    }
    assertSame(429, $last['status'], 'the fifth wrong answer locks recovery');

    $rightWhileLocked = $client->post('/api/safe/recover/check', ['answer' => 'right answer']);
    assertSame(429, $rightWhileLocked['status'], 'the right answer is refused while locked');
});

// =====================================================
// 6. รายการของบัญชีอื่นตอบ 404 เหมือน id ที่ไม่มีอยู่
// =====================================================

test('safe: another account cannot read, update or delete an item id', function (TestClient $_c): void {
    $owner = safeClient('owner');
    safeSetup($owner);
    $itemId = safeCreateItem($owner, 'Owner ' . TEST_RUN_ID, 'owner-secret-' . TEST_RUN_ID);

    $other = safeClient('intruder');
    safeSetup($other);

    $foreign = $other->get('/api/safe/items/' . $itemId . '/secret');
    $missing = $other->get('/api/safe/items/2000000000/secret');
    assertSame(404, $foreign['status']);
    assertSame($missing['status'], $foreign['status']);
    assertSame($missing['body'], $foreign['body'], 'someone else’s id must look exactly like a missing id');

    $put = ['name' => 'Hijacked', 'kind' => 'password', 'username' => '', 'url' => '', 'note' => ''];
    $foreignPut = $other->request('PUT', '/api/safe/items/' . $itemId, $put);
    $missingPut = $other->request('PUT', '/api/safe/items/2000000000', $put);
    assertSame(404, $foreignPut['status']);
    assertSame($missingPut['body'], $foreignPut['body'], 'foreign update must match a missing update');

    $foreignDelete = $other->request('DELETE', '/api/safe/items/' . $itemId, []);
    $missingDelete = $other->request('DELETE', '/api/safe/items/2000000000', []);
    assertSame(404, $foreignDelete['status']);
    assertSame($missingDelete['body'], $foreignDelete['body'], 'foreign delete must match a missing delete');

    $got = $owner->json($owner->get('/api/safe/items/' . $itemId . '/secret'));
    assertSame('owner-secret-' . TEST_RUN_ID, $got['secret'] ?? null, 'the owner’s item must survive');
});

// =====================================================
// 7. ตรวจรูปแบบ PIN ตอนตั้งค่า
// =====================================================

test('safe: setup rejects a short PIN, letters and a mismatched confirmation', function (TestClient $_c): void {
    $client = safeClient('validate');
    $base = ['question' => 'คำถาม', 'answer' => 'คำตอบ', 'hint' => ''];

    $short = $client->post('/api/safe/setup', $base + ['pin' => '12345', 'pin_confirm' => '12345']);
    assertSame(422, $short['status'], 'five digits is not a PIN');

    $letters = $client->post('/api/safe/setup', $base + ['pin' => 'abcdef', 'pin_confirm' => 'abcdef']);
    assertSame(422, $letters['status'], 'letters are not a PIN');

    $mismatch = $client->post('/api/safe/setup', $base + ['pin' => '123456', 'pin_confirm' => '654321']);
    assertSame(422, $mismatch['status'], 'the confirmation must match');

    assertSame(false, $client->json($client->get('/api/safe/status'))['setup'] ?? null, 'nothing should have been saved');
});

// =====================================================
// 8. ล้างตู้เซฟ
// =====================================================

test('safe: reset wipes items and settings', function (TestClient $_c): void {
    $client = safeClient('reset');
    safeSetup($client);
    safeCreateItem($client, 'To purge ' . TEST_RUN_ID, 'purge-me');

    $userId = safeUserId('safe_reset_' . TEST_RUN_ID);
    assertSame(200, $client->post('/api/safe/reset', ['confirm' => true])['status']);

    $status = $client->json($client->get('/api/safe/status'));
    assertSame(false, $status['setup'] ?? null);
    assertSame(false, $status['unlocked'] ?? null);

    $items    = (int)DB::run('SELECT COUNT(*) FROM safe_items WHERE user_id = ?', [$userId])->fetchColumn();
    $settings = (int)DB::run('SELECT COUNT(*) FROM safe_settings WHERE user_id = ?', [$userId])->fetchColumn();
    assertSame(0, $items, 'reset must delete every item');
    assertSame(0, $settings, 'reset must delete the settings row');
});

// =====================================================
// 9. ลิงก์แชร์ไม่รับเมนู safe
// =====================================================

test('safe: a share link asking for safe keeps only the allowed menus', function (TestClient $_c): void {
    $client = safeClient('share');
    $response = $client->post('/api/app-shares', [
        'label' => 'safe share ' . TEST_RUN_ID,
        'menus' => ['safe', 'tasks'],
    ]);
    assertSame(201, $response['status'], 'the share should be created: ' . substr($response['body'], 0, 300));

    $token = (string)($client->json($response)['token'] ?? '');
    assertTrue($token !== '', 'share token expected');

    $stored = DB::run('SELECT menus FROM app_shares WHERE token = ?', [$token])->fetchColumn();
    assertSame(['tasks'], json_decode((string)$stored, true), 'safe must be dropped from the share menus');
});

// =====================================================
// 10. ล็อกแล้วรายการต้องตอบ 423
// =====================================================

test('safe: locking immediately makes item calls answer 423', function (TestClient $_c): void {
    $client = safeClient('lockgate');
    safeSetup($client);
    $id = safeCreateItem($client, 'Lock gate ' . TEST_RUN_ID, 'lock-gate-secret');

    assertSame(200, $client->post('/api/safe/lock', [])['status']);

    foreach ([
        $client->get('/api/safe/items'),
        $client->get('/api/safe/items/' . $id . '/secret'),
        $client->post('/api/safe/items', ['name' => 'x', 'kind' => 'password', 'secret' => 'x']),
        $client->request('PUT', '/api/safe/items/' . $id, ['name' => 'x', 'kind' => 'password']),
        $client->request('DELETE', '/api/safe/items/' . $id, []),
    ] as $response) {
        assertSame(423, $response['status'], 'every item call must be refused while locked');
        assertSame(true, $client->json($response)['locked'] ?? null);
    }

    $status = $client->json($client->get('/api/safe/status'));
    assertSame(false, $status['unlocked'] ?? null);
    assertSame(null, $status['seconds_left'] ?? null);
});

// =====================================================
// 11. ลิงก์แชร์และโทเคนของมันเปิดตู้เซฟไม่ได้ และไม่เห็นคำถาม
// =====================================================

test('safe: a share link and its token reveal nothing about the safe', function (TestClient $_c): void {
    $owner = safeClient('shareleak');
    $question = 'คำถามลับเฉพาะรอบนี้ ' . TEST_RUN_ID;
    safeSetup($owner, '246810', $question, 'Answer-' . TEST_RUN_ID, 'คำใบ้ทดสอบ');

    $share = $owner->post('/api/app-shares', [
        'label' => 'safe leak ' . TEST_RUN_ID,
        'menus' => ['tasks'],
    ]);
    assertSame(201, $share['status'], 'the share should be created: ' . substr($share['body'], 0, 300));
    $token = (string)($owner->json($share)['token'] ?? '');
    assertTrue($token !== '', 'share token expected');

    // (a) แขกที่เปิดลิงก์แชร์: session จำโทเคนไว้ คำขอถัดไปจึงยังอยู่โหมดแชร์
    $guest = new TestClient(TEST_BASE_URL);
    $opened = $guest->get('/shared/' . $token);
    assertTrue(in_array($opened['status'], [200, 302], true), 'the guest should open the shared link: ' . substr($opened['body'], 0, 200));
    assertFalse(str_contains($opened['body'], $question), 'the shared page must not carry the safe question');

    // (b) บัญชีอื่นที่ล็อกอินอยู่และส่งโทเคนมาทาง header
    $other = new TestClient(TEST_BASE_URL);
    $other->login('safe_share_other_' . TEST_RUN_ID, 'TestPass123!');
    $other->headers[] = 'X-Share-Token: ' . $token;

    $visitors = ['guest' => $guest, 'other account' => $other];
    foreach ($visitors as $label => $visitor) {
        foreach (['/api/safe/status', '/api/safe/items', '/safe'] as $path) {
            $response = $visitor->get($path);
            assertSame(403, $response['status'], $label . ' must be refused ' . $path . ': ' . substr($response['body'], 0, 200));
            assertFalse(str_contains($response['body'], $question), $label . ' must not see the question at ' . $path);
        }
    }
});

// =====================================================
// 12. ปลดล็อกแล้วสลับบัญชีในเบราว์เซอร์เดิม: คีย์ของ A ต้องไม่ติดไปหา B
// =====================================================

test('safe: switching account in the same browser does not leave the vault unlocked for the next user', function (TestClient $_c): void {
    $client = safeClient('switchowner');
    safeSetup($client);
    safeCreateItem($client, 'ของ A ' . TEST_RUN_ID, 'a-secret-' . TEST_RUN_ID);
    assertSame(true, $client->json($client->get('/api/safe/status'))['unlocked'] ?? null, 'A is unlocked');

    // บัญชี B มีตัวตนอยู่แล้ว (ล็อกอินผ่านอีก client) แต่ยังไม่ได้ตั้งตู้เซฟ
    safeClient('switchother');

    // เบราว์เซอร์เดิม (session เดียว) ล็อกอินเป็น B
    $switched = $client->post('/api/auth/login', [
        'identifier' => 'safe_switchother_' . TEST_RUN_ID,
        'password'   => 'TestPass123!',
    ]);
    assertSame(200, $switched['status'], 'the second login should succeed: ' . substr($switched['body'], 0, 300));

    $status = $client->json($client->get('/api/safe/status'));
    assertSame(false, $status['setup'] ?? null, 'B has no safe');
    assertSame(false, $status['unlocked'] ?? null, 'the unlocked key of A must not carry over to B');
    assertSame(423, $client->get('/api/safe/items')['status'], 'B must not reach a vault that was never unlocked');
});

// =====================================================
// 13. สถานะกู้คืนของ A ต้องตั้ง PIN ให้บัญชี B ที่ล็อกอินต่อในเบราว์เซอร์เดียวกันไม่ได้
// =====================================================

test('safe: a recovery started by A cannot reset the PIN of the account that logs in next', function (TestClient $_c): void {
    $a = safeClient('recoverswitcha');
    safeSetup($a, '111111', 'คำถามของ A', 'answer A');

    $b = safeClient('recoverswitchb');
    $bPin = '654321';
    safeSetup($b, $bPin, 'คำถามของ B', 'answer B');
    $bItemId = safeCreateItem($b, 'ของ B ' . TEST_RUN_ID, 'b-secret-' . TEST_RUN_ID);
    assertSame(200, $b->post('/api/safe/lock', [])['status'], 'B locks before the switch');

    // A ผ่านคำถามกู้คืน (ได้ DK ของ A มาพักใน session) แล้วเบราว์เซอร์เดียวกันล็อกอินเป็น B
    assertSame(200, $a->post('/api/safe/recover/check', ['answer' => 'answer A'])['status']);
    $switched = $a->post('/api/auth/login', [
        'identifier' => 'safe_recoverswitchb_' . TEST_RUN_ID,
        'password'   => 'TestPass123!',
    ]);
    assertSame(200, $switched['status'], 'the second login should succeed: ' . substr($switched['body'], 0, 300));

    // สถานะกู้คืนของ A ต้องใช้กับ B ไม่ได้
    $attempt = $a->post('/api/safe/recover/pin', ['pin' => '999999', 'pin_confirm' => '999999']);
    assertSame(403, $attempt['status'], 'B must not set a new PIN from A\'s recovery');

    // PIN เดิมของ B ต้องยังเปิดตู้ของ B ได้ และรายการของ B ยังถอดรหัสได้
    assertSame(200, $a->post('/api/safe/unlock', ['pin' => $bPin])['status'], 'B\'s old PIN must still open B\'s safe');
    $got = $a->json($a->get('/api/safe/items/' . $bItemId . '/secret'));
    assertSame('b-secret-' . TEST_RUN_ID, $got['secret'] ?? null, 'B\'s item must still decrypt');
});
