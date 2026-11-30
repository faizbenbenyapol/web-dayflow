<?php
// =====================================================
// tests/integration/remember_login_test.php
//
// REQ-6/REQ-7/EDGE-9: จำอุปกรณ์ 90 วัน, คำขอพร้อมกันด้วยคุกกี้เดียวกันต้องไม่หลุด
// เป็น 401, คุกกี้เก่าที่พ้นช่วงผ่อนผัน 60 วินาทีต้องใช้ไม่ได้, Google Sign-In
// และการสมัครใหม่ต้องจำอุปกรณ์, และการไม่ติ๊กต้องไม่ออกโทเคน
//
// แต่ละเคสใช้บัญชีของตัวเอง เพราะคุกกี้จำอุปกรณ์ผูกกับผู้ใช้และแถวใน DB
// =====================================================

declare(strict_types=1);

require_once ROOT . '/config/database.php';

/**
 * สมัครบัญชีใหม่แล้วล็อกอินด้วย remember_device=true
 * คืน [client, username, password, ผลตอบกลับของ /api/auth/login]
 *
 * @return array{0: TestClient, 1: string, 2: string, 3: array{status:int, body:string, headers:string}}
 */
function rememberAccount(string $label): array
{
    $username = 'rem_' . $label . '_' . TEST_RUN_ID;
    $password = 'TestPass123!';

    $client = new TestClient(TEST_BASE_URL);
    $client->get('/login');
    $registered = $client->post('/api/auth/register', [
        'username'         => $username,
        'email'            => $username . '@example.test',
        'password'         => $password,
        'confirm_password' => $password,
        'display_name'     => $username,
    ]);
    if ($registered['status'] !== 201) {
        throw new RuntimeException('register failed: HTTP ' . $registered['status'] . ' ' . $registered['body']);
    }

    $login = $client->post('/api/auth/login', [
        'identifier'      => $username,
        'password'        => $password,
        'remember_device' => true,
    ]);
    if ($login['status'] !== 200) {
        throw new RuntimeException('login failed: HTTP ' . $login['status'] . ' ' . $login['body']);
    }

    return [$client, $username, $password, $login];
}

/** ค่า dayflow_remember จาก Set-Cookie ของคำตอบ หรือ '' เมื่อไม่มี */
function rememberCookieFrom(array $response): string
{
    return preg_match('/^Set-Cookie:\s*dayflow_remember=([^;]+)/mi', $response['headers'], $m) ? $m[1] : '';
}

/** จำนวนแถว remember_tokens ของผู้ใช้ หรือ -1 เมื่อยังไม่รู้จักผู้ใช้ */
function rememberRowCount(int $userId): int
{
    return (int)DB::run('SELECT COUNT(*) FROM remember_tokens WHERE user_id = ?', [$userId])->fetchColumn();
}

test('login with remember sets a 90-day cookie and row', function (TestClient $_c): void {
    [, , , $login] = rememberAccount('issue');

    $cookie = rememberCookieFrom($login);
    assertTrue((bool)preg_match('/^[a-f0-9]{24}\.[a-f0-9]{64}$/', $cookie), 'a remember cookie should be set');

    [$selector] = explode('.', $cookie, 2);
    $row = DB::run('SELECT * FROM remember_tokens WHERE selector = ?', [$selector])->fetch();
    assertTrue($row !== false, 'the cookie should have a row');
    assertSame(null, $row['rotated_at'], 'a freshly issued token is not rotated');

    $secondsLeft = (int)DB::run(
        'SELECT TIMESTAMPDIFF(SECOND, NOW(), expires_at) FROM remember_tokens WHERE selector = ?',
        [$selector]
    )->fetchColumn();
    assertTrue($secondsLeft >= 90 * 86400 - 120, 'expiry should be a full 90 days ahead, got ' . $secondsLeft . 's');
    assertTrue($secondsLeft <= 90 * 86400 + 5, 'expiry should not be longer than 90 days, got ' . $secondsLeft . 's');
});

test('three fresh clients using one remember cookie all sign in and only one new row is created', function (TestClient $_c): void {
    [, , , $login] = rememberAccount('race');
    $cookie = rememberCookieFrom($login);
    assertTrue($cookie !== '', 'login should hand out a remember cookie');

    [$selector] = explode('.', $cookie, 2);
    $userId = (int)DB::run('SELECT user_id FROM remember_tokens WHERE selector = ?', [$selector])->fetchColumn();
    assertTrue($userId > 0);
    $before = rememberRowCount($userId);

    // แต่ละ client ไม่มี PHP session (cookie jar ว่าง) มีแต่คุกกี้จำอุปกรณ์ตัวเดียวกัน
    for ($i = 1; $i <= 3; $i++) {
        $fresh = new TestClient(TEST_BASE_URL);
        $fresh->headers[] = 'Cookie: dayflow_remember=' . $cookie;
        $response = $fresh->get('/api/tasks');
        assertSame(200, $response['status'], "request {$i} with the same remember cookie should be signed in");
    }

    assertSame($before + 1, rememberRowCount($userId), 'the three requests must rotate the token once, not three times');

    $rotated = DB::run('SELECT rotated_at FROM remember_tokens WHERE selector = ?', [$selector])->fetchColumn();
    assertTrue($rotated !== null, 'the old row is marked rotated instead of deleted');
});

test('the old cookie is rejected once the grace window has passed', function (TestClient $_c): void {
    [, , , $login] = rememberAccount('grace');
    $cookie = rememberCookieFrom($login);
    [$selector] = explode('.', $cookie, 2);

    // ตารางนี้ไม่มี ON UPDATE จึงแก้ expires_at ตรง ๆ ได้ตามที่ CLAUDE.md ระบุ
    DB::run('UPDATE remember_tokens SET expires_at = NOW() - INTERVAL 1 SECOND WHERE selector = ?', [$selector]);

    $fresh = new TestClient(TEST_BASE_URL);
    $fresh->headers[] = 'Cookie: dayflow_remember=' . $cookie;
    assertSame(401, $fresh->get('/api/tasks')['status'], 'an expired old token must not open a session');
});

test('Google sign-in with remember issues a token', function (TestClient $_c): void {
    $client = new TestClient(TEST_BASE_URL);
    $page = $client->get('/login');
    assertSame(200, $page['status']);

    // client id ที่แอปใช้เปรียบเทียบ aud — Google ปลอมคืนค่านี้กลับมาให้ตรงกัน
    $clientId = preg_match('/data-google-client="([^"]*)"/', $page['body'], $m) ? $m[1] : '';
    $email = 'google_rem_' . TEST_RUN_ID . '@example.test';

    $response = $client->post('/api/auth/google', [
        'credential'      => 'fake|' . $clientId . '|' . $email,
        'remember_device' => true,
    ]);
    assertSame(200, $response['status'], 'Google sign-in should succeed: ' . $response['body']);

    $cookie = rememberCookieFrom($response);
    assertTrue($cookie !== '', 'Google sign-in with remember should set the cookie');
    [$selector] = explode('.', $cookie, 2);
    $row = DB::run(
        'SELECT rt.*, u.email FROM remember_tokens rt JOIN users u ON u.id = rt.user_id WHERE rt.selector = ?',
        [$selector]
    )->fetch();
    assertTrue($row !== false, 'the Google sign-in should leave a remember row');
    assertSame($email, $row['email']);
    assertSame(null, $row['rotated_at']);
});

test('leaving remember unticked issues no token', function (TestClient $_c): void {
    [, $username] = rememberAccount('noopt');
    $userId = (int)DB::run('SELECT id FROM users WHERE username = ?', [$username])->fetchColumn();
    $before = rememberRowCount($userId);

    $fresh = new TestClient(TEST_BASE_URL);
    $fresh->get('/login');
    $login = $fresh->post('/api/auth/login', [
        'identifier'      => $username,
        'password'        => 'TestPass123!',
        'remember_device' => false,
    ]);

    assertSame(200, $login['status']);
    assertSame('', rememberCookieFrom($login), 'unticked remember must not set the cookie');
    assertSame($before, rememberRowCount($userId), 'unticked remember must not add a row');

    // session ยังใช้ได้ตามปกติ
    assertSame(200, $fresh->get('/api/tasks')['status']);
});

test('issuing a rotated token sweeps the user’s expired rows', function (TestClient $_c): void {
    [, , , $login] = rememberAccount('sweep');
    $cookie = rememberCookieFrom($login);
    [$selector] = explode('.', $cookie, 2);
    $userId = (int)DB::run('SELECT user_id FROM remember_tokens WHERE selector = ?', [$selector])->fetchColumn();
    assertTrue($userId > 0, 'the login should leave a remember row');

    // การหมุนครั้งแรกออกโทเคนใหม่ (คุกกี้ใหม่มาทาง Set-Cookie)
    $fresh = new TestClient(TEST_BASE_URL);
    $fresh->headers[] = 'Cookie: dayflow_remember=' . $cookie;
    $rotated = $fresh->get('/api/tasks');
    assertSame(200, $rotated['status'], 'the old token should rotate');
    $newCookie = rememberCookieFrom($rotated);
    assertTrue($newCookie !== '', 'the rotation should hand out a new cookie');

    // แถวเก่าเลยช่วงผ่อนผัน 60 วินาทีแล้ว (ตารางนี้ไม่มี ON UPDATE จึงแก้ตรง ๆ ได้)
    DB::run('UPDATE remember_tokens SET expires_at = NOW() - INTERVAL 1 SECOND WHERE selector = ?', [$selector]);

    $next = new TestClient(TEST_BASE_URL);
    $next->headers[] = 'Cookie: dayflow_remember=' . $newCookie;
    assertSame(200, $next->get('/api/tasks')['status'], 'the new token should sign in');

    $expired = (int)DB::run(
        'SELECT COUNT(*) FROM remember_tokens WHERE user_id = ? AND expires_at < NOW()',
        [$userId]
    )->fetchColumn();
    assertSame(0, $expired, 'issuing a token must sweep the user’s expired rows');
});
