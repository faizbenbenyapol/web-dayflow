<?php
// =====================================================
// tests/integration/stock_feeds_test.php
//
// ข่าว Marketaux, เอกสาร SEC, เศรษฐกิจ FRED/BOT และการแยกข้อมูลระหว่างบัญชี
// ทุกคำขอไปที่ตัวปลอมใน tests/fake-llm/router.php ผ่าน env ของ docker-compose.override.yml
// =====================================================

declare(strict_types=1);

/** บัญชีแยกต่อกรณีทดสอบ เพื่อไม่ให้พอร์ตของกรณีหนึ่งไปปนกับอีกกรณี */
function stockFeedsClient(string $label): TestClient
{
    static $clients = [];
    if (isset($clients[$label])) return $clients[$label];

    $client = new TestClient(TEST_BASE_URL);
    $client->login('sfeed_' . $label . '_' . TEST_RUN_ID, 'TestPass123!');
    return $clients[$label] = $client;
}

/** สร้างหุ้นหนึ่งตัวในพอร์ตให้มีข้อมูลตั้งต้น */
function stockFeedsHolding(TestClient $client, string $ticker, string $market = 'US'): void
{
    $response = $client->post('/api/stocks', [
        'ticker'   => $ticker,
        'market'   => $market,
        'side'     => 'buy',
        'quantity' => 1,
        'price'    => 100,
        'fee'      => 0,
        'currency' => $market === 'SET' ? 'THB' : 'USD',
        'txn_date' => '2026-01-15',
    ]);
    if ($response['status'] !== 201) {
        throw new RuntimeException("holding {$ticker} rejected ({$response['status']}): " . $response['body']);
    }
}

/** บันทึกคีย์ของแหล่งข้อมูลหนึ่งอย่าง */
function stockFeedsKey(TestClient $client, string $provider, string $key): void
{
    $response = $client->post('/api/stocks/keys', ['provider' => $provider, 'api_key' => $key]);
    if ($response['status'] !== 200) {
        throw new RuntimeException("key {$provider} rejected ({$response['status']}): " . $response['body']);
    }
}

// --- Marketaux news ---

test('Marketaux news lists the portfolio headlines without leaking the key', function (TestClient $_c): void {
    $client = stockFeedsClient('news_key');
    stockFeedsKey($client, 'marketaux', 'fake-marketaux-key-123');
    stockFeedsHolding($client, 'AAPL');

    $response = $client->get('/api/stocks/news');
    assertSame(200, $response['status'], $response['body']);

    $data = $client->json($response);
    assertTrue(!empty($data['articles']), 'at least one headline expected');
    assertSame('AAPL', $data['articles'][0]['symbols'][0] ?? null);
    assertTrue(str_contains($data['articles'][0]['title'] ?? '', 'AAPL'), 'the headline belongs to AAPL');
    assertTrue(str_starts_with($data['articles'][0]['url'] ?? '', 'https://'), 'the headline has a link');
    assertTrue(($data['articles'][0]['source'] ?? '') !== '', 'the headline has a source');
    assertTrue(($data['articles'][0]['published_at'] ?? '') !== '', 'the headline has a time');
    assertFalse(str_contains($response['body'], 'fake-marketaux-key-123'), 'the key must never reach the browser');
});

test('Marketaux news says a key is needed when none is set', function (TestClient $_c): void {
    $client = stockFeedsClient('news_nokey');
    stockFeedsHolding($client, 'AAPL');

    $response = $client->get('/api/stocks/news');
    assertSame(422, $response['status'], $response['body']);
    assertStringContains('marketaux', $response['body']);
    assertStringContains('needs_key', $response['body']);
});

test('one user\'s news symbols do not appear in another user\'s feed', function (TestClient $_c): void {
    $mine  = stockFeedsClient('news_mine');
    $other = stockFeedsClient('news_other');
    stockFeedsKey($mine, 'marketaux', 'fake-marketaux-key-123');
    stockFeedsKey($other, 'marketaux', 'fake-marketaux-key-123');
    stockFeedsHolding($mine, 'AAPL');
    stockFeedsHolding($other, 'MSFT');

    $mineBody  = $mine->get('/api/stocks/news')['body'];
    $otherBody = $other->get('/api/stocks/news')['body'];

    assertStringContains('AAPL', $mineBody);
    assertFalse(str_contains($mineBody, 'MSFT'), 'MSFT belongs to the other account');
    assertStringContains('MSFT', $otherBody);
    assertFalse(str_contains($otherBody, 'AAPL'), 'AAPL belongs to the first account');
});

// --- SEC EDGAR ---

test('SEC filings list 10-K, 10-Q and 8-K for a US holding without a key', function (TestClient $_c): void {
    $client = stockFeedsClient('sec_us');
    stockFeedsHolding($client, 'AAPL');

    $response = $client->get('/api/stocks/filings');
    assertSame(200, $response['status'], $response['body']);

    $data = $client->json($response);
    assertSame('AAPL', $data['ticker'] ?? null);
    assertContains('AAPL', $data['tickers'] ?? []);

    $forms = array_column($data['filings'] ?? [], 'form');
    foreach (['10-K', '10-Q', '8-K'] as $form) {
        assertContains($form, $forms, $form . ' should be listed');
    }
    assertNotContains('4', $forms, 'other SEC forms are filtered out');

    $first = $data['filings'][0] ?? [];
    assertTrue(str_contains($first['url'] ?? '', 'sec.gov/Archives/edgar/data/320193/'), 'the document links to sec.gov');
});

test('a .BK ticker gets the US-only SEC message', function (TestClient $_c): void {
    $client = stockFeedsClient('sec_bk');
    stockFeedsHolding($client, 'PTT.BK', 'SET');

    $response = $client->get('/api/stocks/filings?ticker=PTT.BK');
    assertSame(200, $response['status'], $response['body']);

    $data = $client->json($response);
    assertTrue($data['us_only'] ?? false, 'the response is marked US-only');
    assertStringContains('สหรัฐ', (string)($data['message'] ?? ''));
    assertSame([], $data['filings'] ?? []);

    // A portfolio with only Thai holdings also explains why SEC has nothing.
    $default = $client->json($client->get('/api/stocks/filings'));
    assertTrue($default['us_only'] ?? false, 'a Thai-only portfolio shows the US-only note');
});

test('SEC filings for one user never include another user\'s ticker', function (TestClient $_c): void {
    $mine  = stockFeedsClient('sec_mine');
    $other = stockFeedsClient('sec_other');
    stockFeedsHolding($mine, 'AAPL');
    stockFeedsHolding($other, 'MSFT');

    $mineData  = $mine->json($mine->get('/api/stocks/filings'));
    $otherData = $other->json($other->get('/api/stocks/filings'));

    assertSame('AAPL', $mineData['ticker'] ?? null);
    assertSame('MSFT', $otherData['ticker'] ?? null);
    assertNotContains('MSFT', $mineData['tickers'] ?? []);
    assertNotContains('AAPL', $otherData['tickers'] ?? []);
});

test('SEC refuses a malformed ticker', function (TestClient $_c): void {
    $client = stockFeedsClient('sec_bad');
    assertSame(422, $client->get('/api/stocks/filings?ticker=not%20a%20ticker')['status']);
});

// --- FRED and BOT ---

test('economy returns FRED cards and the BOT USD/THB rate without leaking keys', function (TestClient $_c): void {
    $client = stockFeedsClient('econ_keys');
    stockFeedsKey($client, 'fred', 'fake-fred-key-123456');
    stockFeedsKey($client, 'bot', 'fake-bot-client-id-123');

    $response = $client->get('/api/stocks/economy');
    assertSame(200, $response['status'], $response['body']);

    $data = $client->json($response);
    $cards = $data['fred']['cards'] ?? [];
    assertSame(4, count($cards), 'four FRED series expected');
    assertSame('FEDFUNDS', $cards[0]['id'] ?? null);
    assertSame(5.33, round((float)$cards[0]['value'], 2));
    assertTrue(abs((float)$cards[0]['change'] - 0.08) < 0.001, 'the change is latest minus previous');

    assertSame(34.35, round((float)($data['bot']['rate'] ?? 0), 2));
    assertSame(2.5, round((float)($data['bot']['policy_rate'] ?? 0), 2), 'the BOT policy rate is shown when available');

    assertFalse(str_contains($response['body'], 'fake-fred-key-123456'));
    assertFalse(str_contains($response['body'], 'fake-bot-client-id-123'));
});

test('economy says which keys are needed when none are set', function (TestClient $_c): void {
    $client = stockFeedsClient('econ_nokey');

    $response = $client->get('/api/stocks/economy');
    assertSame(422, $response['status'], $response['body']);
    assertStringContains('fred', $response['body']);
    assertStringContains('bot', $response['body']);
    assertStringContains('needs_key', $response['body']);
});

test('economy reports the section whose key is missing', function (TestClient $_c): void {
    $client = stockFeedsClient('econ_fred_only');
    stockFeedsKey($client, 'fred', 'fake-fred-key-123456');

    $response = $client->get('/api/stocks/economy');
    assertSame(200, $response['status'], $response['body']);

    $data = $client->json($response);
    assertFalse($data['fred']['needs_key'] ?? true, 'FRED has a key');
    assertTrue($data['bot']['needs_key'] ?? false, 'BOT still needs a key');
    assertSame(null, $data['bot']['rate'] ?? null);
});

test('one user having feed keys does not give another user their data', function (TestClient $_c): void {
    $owner = stockFeedsClient('econ_owner');
    $other = stockFeedsClient('econ_other');
    stockFeedsKey($owner, 'fred', 'fake-fred-key-123456');
    stockFeedsKey($owner, 'bot', 'fake-bot-client-id-123');

    assertSame(200, $owner->get('/api/stocks/economy')['status']);
    assertSame(422, $other->get('/api/stocks/economy')['status'], 'keys are per account');
});

// --- Keys and the price fallback ---

test('feed keys are tested through their own providers', function (TestClient $_c): void {
    $client = stockFeedsClient('feed_keytest');
    $cases = [
        'marketaux' => 'fake-marketaux-key-123',
        'fred'      => 'fake-fred-key-123456',
        'bot'       => 'fake-bot-client-id-123',
    ];
    foreach ($cases as $provider => $key) {
        stockFeedsKey($client, $provider, $key);
        $response = $client->post('/api/stocks/keys/test', ['provider' => $provider]);
        assertSame(200, $response['status'], $provider . ' test failed: ' . $response['body']);
    }
});

test('a Marketaux key is not tried as a price provider', function (TestClient $_c): void {
    $client = stockFeedsClient('feed_price');
    stockFeedsKey($client, 'marketaux', 'fake-marketaux-key-123');
    $ticker = 'MK' . strtoupper(substr(TEST_RUN_ID, 0, 6));
    stockFeedsHolding($client, $ticker);

    $response = $client->post('/api/stocks/refresh', ['tickers' => [$ticker]]);
    assertSame(200, $response['status'], $response['body']);

    $data = $client->json($response);
    assertContains($ticker, $data['updated'] ?? [], 'the price is still updated');
    assertSame('yahoo', $data['provider'] ?? null, 'the fallback ignores feed keys and uses Yahoo');
});

// --- Access ---

test('the new stock feed endpoints need a session', function (TestClient $_c): void {
    $anonymous = new TestClient(TEST_BASE_URL);

    foreach (['/api/stocks/news', '/api/stocks/filings', '/api/stocks/economy'] as $path) {
        assertContains($anonymous->get($path)['status'], [401, 302], $path . ' must require a session');
    }
});
