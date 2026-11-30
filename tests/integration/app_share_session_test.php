<?php
// =====================================================
// tests/integration/app_share_session_test.php
//
// REQ-19/20/21, EDGE-8: a share token must not take over the session of a
// signed-in owner, and Back inside an installed share link must leave the app.
//
// The suite looks at what is actually rendered (the share top bar) and whose
// rows an API answers with, so it would fail if the token were read back from
// the session for a signed-in browser.
// =====================================================

declare(strict_types=1);

require_once ROOT . '/config/database.php';

/** Account for this suite; one per label so each visitor gets a clean session. */
function appShareSessionClient(string $label): TestClient
{
    static $clients = [];
    if (isset($clients[$label])) return $clients[$label];

    $client = new TestClient(TEST_BASE_URL);
    $client->login('aps_' . $label . '_' . TEST_RUN_ID, 'TestPass123!');
    return $clients[$label] = $client;
}

/** Creates a share link and returns the API answer (token, link). */
function appShareCreate(TestClient $owner, array $menus): array
{
    $created = $owner->json($owner->post('/api/app-shares', [
        'label' => 'suite share ' . TEST_RUN_ID,
        'menus' => $menus,
    ]));
    assertTrue(
        (bool)preg_match('/^[a-f0-9]{64}$/', (string)($created['token'] ?? '')),
        'expected a 64-char token: ' . json_encode($created)
    );
    return $created;
}

/**
 * Follows the one redirect /shared/<token> answers with, by hand (TestClient
 * never follows), and returns the followed path and its response.
 *
 * @return array{path:string, response:array{status:int, body:string, headers:string}}
 */
function appShareFollow(TestClient $client, array $response): array
{
    assertSame(302, $response['status'], 'opening the link should redirect');
    assertTrue(
        (bool)preg_match('/^Location:\s*(\S+)/mi', $response['headers'], $m),
        'the redirect should carry a Location header'
    );

    $location = trim($m[1]);
    $path = (string)parse_url($location, PHP_URL_PATH);
    $query = parse_url($location, PHP_URL_QUERY);
    if (is_string($query) && $query !== '') $path .= '?' . $query;

    return ['path' => $path, 'response' => $client->get($path)];
}

// The bar header.php prints only in share mode.
const APP_SHARE_TOPBAR = 'คุณกำลังดูของที่ถูกแชร์';

test('a signed-in owner returns to the dashboard when the token leaves the URL', function (TestClient $_c): void {
    $owner = appShareSessionClient('owner');
    $token = appShareCreate($owner, ['tasks', 'notes'])['token'];

    $follow = appShareFollow($owner, $owner->get('/shared/' . $token));
    assertStringContains('share=' . $token, $follow['path'], 'the follow-up URL carries the token');
    assertSame(200, $follow['response']['status'], 'the first shared menu opens');
    assertStringContains(APP_SHARE_TOPBAR, $follow['response']['body'], 'the follow-up page is in share mode');

    // Same browser, same session, but no token in this request: it must be the
    // owner's own dashboard again, not a redirect into a shared menu.
    $home = $owner->get('/');
    assertSame(200, $home['status'], 'the owner dashboard should render');
    assertFalse(str_contains($home['body'], APP_SHARE_TOPBAR), 'no share bar without a token in the request');
    assertStringContains('qcTodayForm', $home['body'], 'and it is really the dashboard');
});

test('a signed-in viewer reaches the owner data only through the X-Share-Token header', function (TestClient $_c): void {
    $owner = appShareSessionClient('owner');
    $viewer = appShareSessionClient('viewer');
    $token = appShareCreate($owner, ['tasks'])['token'];

    $ownerTitle  = 'งานของเจ้าของ ' . TEST_RUN_ID;
    $viewerTitle = 'งานของผู้ดู ' . TEST_RUN_ID;
    $owner->post('/api/tasks', ['title' => $ownerTitle, 'quadrant' => 1]);
    $viewer->post('/api/tasks', ['title' => $viewerTitle, 'quadrant' => 1]);

    // The share page's fetch wrapper sends the token as a header.
    $viewer->headers[] = 'X-Share-Token: ' . $token;
    $sharedView = $viewer->get('/api/tasks');
    assertSame(200, $sharedView['status']);
    assertStringContains($ownerTitle, $sharedView['body'], 'the header selects the share owner');
    assertFalse(str_contains($sharedView['body'], $viewerTitle), 'and not the signed-in viewer');

    $write = $viewer->post('/api/tasks', ['title' => 'เขียนผ่านลิงก์ ' . TEST_RUN_ID, 'quadrant' => 1]);
    assertSame(403, $write['status'], 'the shared view stays read-only');

    // Without the header the very same account gets its own rows again.
    array_pop($viewer->headers);
    $ownView = $viewer->get('/api/tasks');
    assertSame(200, $ownView['status']);
    assertStringContains($viewerTitle, $ownView['body'], 'without the header the viewer sees their own data');
    assertFalse(str_contains($ownView['body'], $ownerTitle), 'and never the share owner\'s data');
});

test('a guest still keeps the share token in the session', function (TestClient $_c): void {
    $token = appShareCreate(appShareSessionClient('owner'), ['finance'])['token'];

    $guest = new TestClient(TEST_BASE_URL);
    $follow = appShareFollow($guest, $guest->get('/shared/' . $token));
    assertSame(200, $follow['response']['status']);
    assertStringContains(APP_SHARE_TOPBAR, $follow['response']['body']);

    // No query string this time: a guest relies on the session, as before.
    $finance = $guest->get('/finance');
    assertSame(200, $finance['status'], 'the guest session remembers the link');
    assertStringContains(APP_SHARE_TOPBAR, $finance['body'], 'and the page is still in share mode');
});

test('a deleted token in the URL ends share mode with the expired page', function (TestClient $_c): void {
    $owner = appShareSessionClient('owner');
    $live = appShareCreate($owner, ['tasks', 'finance']);
    $dead = appShareCreate($owner, ['tasks', 'finance']);

    $shares = $owner->json($owner->get('/api/app-shares'))['shares'] ?? [];
    $deadId = 0;
    foreach ($shares as $share) {
        if (($share['token'] ?? '') === $dead['token']) $deadId = (int)$share['id'];
    }
    assertTrue($deadId > 0, 'the link to delete should be listed');
    assertSame(200, $owner->request('DELETE', '/api/app-shares/' . $deadId, [])['status']);

    // The guest first holds a live token in the session...
    $guest = new TestClient(TEST_BASE_URL);
    appShareFollow($guest, $guest->get('/shared/' . $live['token']));
    assertSame(200, $guest->get('/finance')['status'], 'the live link opens finance');

    // ...but a dead token carried by the request must stop right there: the
    // expired page, not the guest's fallback (there is no account) or a loop.
    $deadResponse = $guest->get('/finance?share=' . $dead['token']);
    assertSame(410, $deadResponse['status'], 'a deleted token must answer 410');
    assertStringContains('ลิงก์นี้ใช้ไม่ได้แล้ว', $deadResponse['body'], 'and show the expired page');
    assertFalse(
        str_contains($deadResponse['body'], APP_SHARE_TOPBAR),
        'a deleted token must not show share mode'
    );

    // The old entry point answers 410, and the login page still renders.
    assertSame(410, $guest->get('/shared/' . $dead['token'])['status']);
    assertSame(200, $guest->get('/login')['status'], 'no error page loop');
});

test('a dead share token from a signed-in viewer never falls back to their own account', function (TestClient $_c): void {
    $owner = appShareSessionClient('owner');
    $viewer = appShareSessionClient('viewer');
    $dead = appShareCreate($owner, ['tasks']);

    $shares = $owner->json($owner->get('/api/app-shares'))['shares'] ?? [];
    $deadId = 0;
    foreach ($shares as $share) {
        if (($share['token'] ?? '') === $dead['token']) $deadId = (int)$share['id'];
    }
    assertTrue($deadId > 0, 'the link to delete should be listed');
    assertSame(200, $owner->request('DELETE', '/api/app-shares/' . $deadId, [])['status']);

    $viewerTitle = 'งานของผู้ดูที่ต้องไม่หลุด ' . TEST_RUN_ID;
    $viewer->post('/api/tasks', ['title' => $viewerTitle, 'quadrant' => 1]);
    $viewer->headers[] = 'X-Share-Token: ' . $dead['token'];

    $read = $viewer->get('/api/tasks');
    assertSame(410, $read['status'], 'the API must stop at the dead token');
    assertSame(true, $viewer->json($read)['share_expired'] ?? null, 'the answer must say the share expired');
    assertFalse(str_contains($read['body'], $viewerTitle), 'the viewer\'s own tasks must not leak');

    $writeTitle = 'ไม่ควรถูกสร้าง ' . TEST_RUN_ID;
    $write = $viewer->post('/api/tasks', ['title' => $writeTitle, 'quadrant' => 1]);
    assertSame(410, $write['status'], 'a write must be refused at the dead token');

    $viewerId = (int)DB::run(
        'SELECT id FROM users WHERE username = ?',
        ['aps_viewer_' . TEST_RUN_ID]
    )->fetchColumn();
    assertTrue($viewerId > 0, 'the viewer account should exist');
    $created = (int)DB::run(
        'SELECT COUNT(*) FROM tasks WHERE user_id = ? AND title = ?',
        [$viewerId, $writeTitle]
    )->fetchColumn();
    assertSame(0, $created, 'no task row may be created for the viewer');
});
