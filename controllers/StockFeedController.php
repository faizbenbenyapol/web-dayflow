<?php
// =====================================================
// controllers/StockFeedController.php — ข่าวหุ้น เอกสาร SEC และเศรษฐกิจ
//
// สาม endpoint ของแท็บใหม่ในหน้าหุ้น: Marketaux, SEC EDGAR และ FRED+BOT
// คีย์ของผู้ใช้ถูกอ่านใน StockFeed ฝั่งเซิร์ฟเวอร์เท่านั้น ไม่เคยส่งออกไป
// =====================================================

class StockFeedController
{
    /** ข่าวล่าสุดของหุ้นที่ถือ/ติดตาม; ต้องมีคีย์ Marketaux */
    public function apiNews(): void
    {
        $userId = Auth::userId();
        if (StockApiKey::get($userId, 'marketaux') === '') {
            Response::json(['error' => 'ยังไม่ได้ตั้งค่า API key ของ Marketaux', 'needs_key' => 'marketaux'], 422);
        }

        try {
            Response::json(StockFeed::news($userId));
        } catch (Throwable $e) {
            Response::json(['error' => 'โหลดข่าวไม่สำเร็จ: ' . $e->getMessage()], 502);
        }
    }

    /** เอกสาร 10-K/10-Q/8-K ของหุ้นสหรัฐในพอร์ต; SEC ไม่ต้องใช้คีย์ */
    public function apiFilings(): void
    {
        $userId = Auth::userId();
        $ticker = strtoupper(trim((string)Request::query('ticker', '')));

        if ($ticker !== '' && !preg_match('/^[A-Z0-9.\-]{1,20}$/', $ticker)) {
            Response::json(['error' => 'Ticker ไม่ถูกต้อง'], 422);
        }

        try {
            Response::json(StockFeed::filings($userId, $ticker));
        } catch (Throwable $e) {
            Response::json(['error' => 'โหลดเอกสาร SEC ไม่สำเร็จ: ' . $e->getMessage()], 502);
        }
    }

    /** ค่า FRED กับอัตรา USD/THB จาก BOT; ต้องมีคีย์อย่างน้อยหนึ่งตัว */
    public function apiEconomy(): void
    {
        $userId = Auth::userId();
        $hasFred = StockApiKey::get($userId, 'fred') !== '';
        $hasBot  = StockApiKey::get($userId, 'bot') !== '';

        if (!$hasFred && !$hasBot) {
            Response::json([
                'error'     => 'ยังไม่ได้ตั้งค่า API key ของ FRED และ BOT',
                'needs_key' => ['fred', 'bot'],
            ], 422);
        }

        try {
            Response::json(StockFeed::economy($userId));
        } catch (Throwable $e) {
            Response::json(['error' => 'โหลดข้อมูลเศรษฐกิจไม่สำเร็จ: ' . $e->getMessage()], 502);
        }
    }
}
