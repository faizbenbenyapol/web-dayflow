<?php
// =====================================================
// controllers/StockKeyController.php — price-provider API keys
// =====================================================

class StockKeyController
{
    public function apiList(): void
    {
        Response::json([
            'keys'      => StockApiKey::listForUser(Auth::userId()),
            'providers' => StockApiKey::PROVIDERS,
        ]);
    }

    /** บันทึกคีย์ของผู้ให้บริการ; คีย์ว่างคือลบ และ Alpaca ต้องเป็นรูปแบบ KEY_ID:SECRET */
    public function apiSave(): void
    {
        $userId   = Auth::userId();
        $provider = Request::rawInput('provider', '');
        $apiKey   = trim((string)Request::rawInput('api_key', ''));

        if (!in_array($provider, StockApiKey::PROVIDERS, true)) {
            Response::json(['error' => 'ผู้ให้บริการไม่ถูกต้อง'], 422);
        }
        if ($apiKey === '') {
            StockApiKey::delete($userId, $provider);
            Response::json(['ok' => true, 'deleted' => true]);
        }
        if ($provider === 'alpaca' && !preg_match('/^[^:\s]+:[^:\s]+$/', $apiKey)) {
            Response::json(['error' => 'คีย์ Alpaca ต้องอยู่ในรูปแบบ KEY_ID:SECRET'], 422);
        }
        if (strlen($apiKey) < 8) {
            Response::json(['error' => 'API key สั้นเกินไป'], 422);
        }
        StockApiKey::save($userId, $provider, $apiKey);
        Response::json(['ok' => true]);
    }

    /** ทดสอบคีย์ด้วยการขอราคา AAPL โดยใช้คีย์ที่ส่งมาหรือคีย์ที่บันทึกไว้ */
    public function apiTest(): void
    {
        $userId   = Auth::userId();
        $provider = Request::rawInput('provider', '');
        $apiKey   = trim((string)Request::rawInput('api_key', ''));

        if (!in_array($provider, StockApiKey::PROVIDERS, true)) {
            Response::json(['error' => 'ผู้ให้บริการไม่ถูกต้อง'], 422);
        }
        if ($apiKey === '') $apiKey = StockApiKey::get($userId, $provider);
        if ($apiKey === '') Response::json(['error' => 'ยังไม่มี API key'], 422);

        try {
            if (in_array($provider, StockApiKey::PRICE_PROVIDERS, true)) {
                $q = StockQuote::fetch($provider, $apiKey, 'AAPL');
                Response::json(['ok' => true, 'message' => 'ใช้งานได้ · AAPL = ' . $q['price']]);
            }
            Response::json(['ok' => true, 'message' => StockFeed::testProvider($provider, $apiKey)]);
        } catch (Throwable $e) {
            Response::json(['error' => $e->getMessage()], 400);
        }
    }

    public function apiDelete(string $provider): void
    {
        StockApiKey::delete(Auth::userId(), $provider);
        Response::json(['ok' => true]);
    }
}
