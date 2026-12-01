<?php
// =====================================================
// tests/fake-llm/router.php — OpenAI ปลอมสำหรับทดสอบผู้ให้บริการ AI (เฟส 5) ห้ามใช้ใน production
//
// รันด้วย PHP built-in server: service fake-llm ใน docker-compose.override.yml (พอร์ต 8091)
// ตอบเฉพาะที่ core/LlmClient.php ใช้: GET /v1/models และ POST /v1/chat/completions
// ประตูหลังสำหรับ test:
//   POST /_fake/reset      ล้างคิว คำตอบ และคำขอที่บันทึกไว้
//   POST /_fake/queue      body {"replies":[string,...]} ต่อท้ายคิวคำตอบ
//   GET  /_fake/requests   body ที่ AI ปลอมได้รับทั้งหมด
// =====================================================

declare(strict_types=1);

const STATE_FILE = '/tmp/fake-llm/state.json';

@mkdir(dirname(STATE_FILE), 0777, true);
$method = $_SERVER['REQUEST_METHOD'];
$path   = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$body   = json_decode(file_get_contents('php://input') ?: '', true);
$body   = is_array($body) ? $body : [];

/** อ่าน แก้ แล้วเขียนสถานะทั้งหมดใต้ lock เดียว @return mixed ผลของ $change */
function withState(callable $change): mixed
{
    $handle = fopen(STATE_FILE, 'c+');
    flock($handle, LOCK_EX);
    $state = json_decode(stream_get_contents($handle) ?: '', true) ?: ['queue' => [], 'requests' => []];
    $result = $change($state);
    ftruncate($handle, 0);
    rewind($handle);
    fwrite($handle, json_encode($state));
    flock($handle, LOCK_UN);
    fclose($handle);
    return $result;
}

/** ตอบ JSON แล้วจบคำขอ */
function reply(int $status, array $payload): never
{
    header('Content-Type: application/json');
    http_response_code($status);
    echo json_encode($payload);
    exit;
}

// ---------- ประตูหลังสำหรับ test ----------
if ($path === '/_fake/reset' && $method === 'POST') {
    withState(function (array &$s): void { $s = ['queue' => [], 'requests' => []]; });
    reply(200, ['ok' => true]);
}
if ($path === '/_fake/queue' && $method === 'POST') {
    withState(function (array &$s) use ($body): void {
        foreach (($body['replies'] ?? []) as $text) $s['queue'][] = (string)$text;
    });
    reply(200, ['ok' => true]);
}
if ($path === '/_fake/requests') {
    reply(200, ['requests' => withState(fn(array $s) => $s['requests'])]);
}

// ---------- แหล่งราคาหุ้นปลอม (ให้ StockQuote ใช้ตอนทดสอบ) ----------
// Yahoo: GET /v8/finance/chart/{ticker}
if (preg_match('#^/v8/finance/chart/([^/]+)$#', $path, $m) && $method === 'GET') {
    $symbol = urldecode($m[1]);
    reply(200, ['chart' => ['result' => [['meta' => [
        'currency'           => str_ends_with($symbol, '.BK') ? 'THB' : 'USD',
        'regularMarketPrice' => 101.5,
        'chartPreviousClose' => 100.0,
    ]]]]]);
}

// FMP: GET /stable/quote?symbol=...&apikey=...
if ($path === '/stable/quote' && $method === 'GET') {
    $symbol = (string)($_GET['symbol'] ?? '');
    // ticker ที่ขึ้นต้นด้วย FMPFAIL ใช้ทดสอบว่าล้มแล้วตกลงไปหา Yahoo ได้
    if (str_starts_with($symbol, 'FMPFAIL')) {
        reply(500, ['error' => 'fake fmp failure']);
    }
    reply(200, [[
        'symbol'        => $symbol,
        'price'         => 202.5,
        'previousClose' => 200.0,
        'pe'            => 18.4,
        'eps'           => 11.0,
    ]]);
}

// Alpaca: GET /v2/stocks/{symbol}/snapshot (ต้องมีคีย์คู่ KEY_ID:SECRET)
if (preg_match('#^/v2/stocks/([^/]+)/snapshot$#', $path, $m) && $method === 'GET') {
    if (empty($_SERVER['HTTP_APCA_API_KEY_ID']) || empty($_SERVER['HTTP_APCA_API_SECRET_KEY'])) {
        reply(401, ['message' => 'unauthorized']);
    }
    reply(200, [
        'latestTrade'  => ['p' => 301.25],
        'prevDailyBar' => ['c' => 300.0],
    ]);
}

// ---------- แหล่งข่าว เอกสาร SEC และข้อมูลเศรษฐกิจปลอม ----------

// Marketaux: GET /v1/news/all?symbols=AAPL,MSFT&api_token=...
if ($path === '/v1/news/all' && $method === 'GET') {
    if (empty($_GET['api_token'])) {
        reply(401, ['error' => ['message' => 'missing api token']]);
    }
    $symbols = array_values(array_filter(array_map('trim', explode(',', (string)($_GET['symbols'] ?? 'AAPL')))));
    $limit   = max(1, min(10, (int)($_GET['limit'] ?? 10)));
    $data    = [];
    foreach (array_slice($symbols, 0, $limit) as $i => $symbol) {
        $data[] = [
            'uuid'         => 'fake-' . strtolower($symbol) . '-' . $i,
            'title'        => 'Fake headline for ' . $symbol,
            'url'          => 'https://news.example.com/' . rawurlencode($symbol),
            'source'       => 'Fake News',
            'published_at' => '2026-01-15T09:30:00.000000Z',
            'entities'     => [['symbol' => $symbol, 'name' => $symbol]],
        ];
    }
    reply(200, ['meta' => ['found' => count($data)], 'data' => $data]);
}

// SEC: GET /files/company_tickers.json (ต้องมี User-Agent ที่บอกผู้เรียก)
if ($path === '/files/company_tickers.json' && $method === 'GET') {
    if (empty($_SERVER['HTTP_USER_AGENT'])) {
        reply(403, ['error' => 'missing user agent']);
    }
    reply(200, [
        '0' => ['cik_str' => 320193,  'ticker' => 'AAPL', 'title' => 'Apple Inc.'],
        '1' => ['cik_str' => 789019,  'ticker' => 'MSFT', 'title' => 'Microsoft Corporation'],
        '2' => ['cik_str' => 1318605, 'ticker' => 'TSLA', 'title' => 'Tesla, Inc.'],
    ]);
}

// SEC: GET /submissions/CIK##########.json
if (preg_match('#^/submissions/CIK(\d{10})\.json$#', $path, $m) && $method === 'GET') {
    if (empty($_SERVER['HTTP_USER_AGENT'])) {
        reply(403, ['error' => 'missing user agent']);
    }
    $cik  = (int)$m[1];
    $name = [320193 => 'Apple Inc.', 789019 => 'Microsoft Corporation', 1318605 => 'Tesla, Inc.'][$cik] ?? 'Fake Company';
    reply(200, [
        'cik'  => (string)$cik,
        'name' => $name,
        'filings' => ['recent' => [
            'accessionNumber' => ['0000320193-26-000010', '0000320193-26-000011', '0000320193-26-000012', '0000320193-26-000013'],
            'filingDate'      => ['2026-02-01', '2026-01-15', '2025-12-20', '2025-12-01'],
            'reportDate'      => ['2025-12-31', '2025-09-30', '2025-11-30', '2025-11-01'],
            'form'            => ['10-K', '10-Q', '8-K', '4'],
            'primaryDocument' => ['aapl-20251231.htm', 'aapl-20250930.htm', 'aapl-8k.htm', 'doc4.xml'],
        ]],
    ]);
}

// FRED: GET /fred/series/observations?series_id=...&api_key=...
if ($path === '/fred/series/observations' && $method === 'GET') {
    $key = (string)($_GET['api_key'] ?? '');
    if ($key === '') reply(400, ['error' => 'missing api_key']);
    $series = (string)($_GET['series_id'] ?? '');
    $values = [
        'FEDFUNDS' => ['5.33', '5.25'],
        'CPIAUCSL' => ['321.50', '320.10'],
        'UNRATE'   => ['4.10', '4.20'],
        'DGS10'    => ['4.25', '4.31'],
    ];
    if (!isset($values[$series])) reply(404, ['error' => 'series not found']);
    reply(200, ['observations' => [
        ['date' => '2026-01-01', 'value' => $values[$series][0]],
        ['date' => '2025-12-01', 'value' => $values[$series][1]],
    ]]);
}

// BOT: GET /bot/public/Stat-ExchangeRate/v2/DAILY_AVG_EXG_RATE/?currency=USD
if ($path === '/bot/public/Stat-ExchangeRate/v2/DAILY_AVG_EXG_RATE/' && $method === 'GET') {
    if (empty($_SERVER['HTTP_X_IBM_CLIENT_ID'])) {
        reply(401, ['error' => 'missing X-IBM-Client-Id']);
    }
    reply(200, ['result' => ['data' => ['data_detail' => [
        ['period' => '2026-01-15', 'currency_id' => 'USD', 'currency_name_eng' => 'US Dollar', 'buying_sight' => 34.10, 'selling' => 34.60, 'mid_rate' => 34.35],
        ['period' => '2026-01-14', 'currency_id' => 'USD', 'currency_name_eng' => 'US Dollar', 'buying_sight' => 34.05, 'selling' => 34.55, 'mid_rate' => 34.30],
    ]]]]);
}

// BOT: GET /bot/public/Stat-InterestRate/v2/PolicyRate/
if ($path === '/bot/public/Stat-InterestRate/v2/PolicyRate/' && $method === 'GET') {
    if (empty($_SERVER['HTTP_X_IBM_CLIENT_ID'])) {
        reply(401, ['error' => 'missing X-IBM-Client-Id']);
    }
    reply(200, ['result' => ['data' => ['data_detail' => [
        ['period' => '2026-01-10', 'rate' => '2.50'],
    ]]]]);
}

// ---------- ตรวจคีย์ปลอม ----------
$token = preg_replace('/^Bearer\s+/i', '', $_SERVER['HTTP_AUTHORIZATION'] ?? '');
if ($token === 'bad-key')  reply(401, ['error' => ['message' => 'Incorrect API key provided']]);
if ($token === 'broke-key') reply(402, ['error' => ['message' => 'Insufficient balance']]);

// ---------- OpenAI-compatible ----------
if ($path === '/v1/models' && $method === 'GET') {
    reply(200, ['data' => [['id' => 'fake-model']]]);
}

if ($path === '/v1/chat/completions' && $method === 'POST') {
    $content = withState(function (array &$s) use ($body): string {
        $s['requests'][] = $body;
        return array_shift($s['queue']) ?? '{"reply":"คิวว่าง"}';
    });
    reply(200, ['choices' => [['message' => ['role' => 'assistant', 'content' => $content]]]]);
}

reply(404, ['error' => ['message' => "No fake route for {$method} {$path}"]]);
