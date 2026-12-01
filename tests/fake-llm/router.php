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
