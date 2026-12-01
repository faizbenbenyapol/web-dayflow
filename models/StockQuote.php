<?php
// =====================================================
// models/StockQuote.php — live quotes from the configured price provider
// =====================================================

final class StockQuote
{
    /**
     * A live quote: price, previous close and, where the provider has them,
     * valuation ratios (pe, forward_pe, peg, p_fcf, eps).
     *
     * @throws RuntimeException when the provider has no price for the ticker
     */
    public static function fetch(string $provider, string $key, string $ticker): array
    {
        return match ($provider) {
            'finnhub'      => self::finnhub($key, $ticker),
            'fmp'          => self::fmp($key, $ticker),
            'alpaca'       => self::alpaca($key, $ticker),
            'alphavantage' => self::alphaVantage($key, $ticker),
            'twelvedata'   => self::twelveData($key, $ticker),
            'yahoo'        => self::yahoo($ticker),
            default        => throw new RuntimeException('Provider ไม่รองรับ'),
        };
    }

    /**
     * ดึงราคาโดยไล่ผู้ให้บริการที่มีคีย์ตามลำดับ แล้วปิดท้ายด้วย Yahoo ที่ไม่ต้องมีคีย์
     * คืนราคาพร้อมชื่อผู้ให้บริการที่ตอบสำเร็จ ตัวแรกที่ได้ผลชนะ
     *
     * @throws RuntimeException เมื่อทุกเจ้าใช้ไม่ได้ (เก็บ error สุดท้ายไว้)
     */
    public static function refreshAny(int $userId, string $ticker): array
    {
        $lastError = null;

        foreach (StockApiKey::PRICE_PROVIDERS as $provider) {
            $key = StockApiKey::get($userId, $provider);
            if ($key === '') continue;
            try {
                $quote = self::refresh($provider, $key, $ticker);
                return $quote + ['provider' => $provider];
            } catch (Throwable $e) {
                $lastError = $e;
            }
        }

        // Yahoo เป็นตัวสำรองสุดท้ายเสมอ เพราะไม่ต้องใช้คีย์
        try {
            $quote = self::refresh('yahoo', '', $ticker);
            return $quote + ['provider' => 'yahoo'];
        } catch (Throwable $e) {
            $lastError = $e;
        }

        throw $lastError;
    }

    /** Fetches a quote and stores it in the shared price cache. */
    public static function refresh(string $provider, string $key, string $ticker): array
    {
        $q = self::fetch($provider, $key, $ticker);
        StockPriceCache::upsert(
            $ticker,
            $q['price'],
            $q['prev_close'],
            $q['currency'],
            $q['pe'] ?? null,
            $q['forward_pe'] ?? null,
            $q['peg'] ?? null,
            $q['p_fcf'] ?? null,
            $q['eps'] ?? null
        );
        return $q;
    }

    private static function get(string $url): array
    {
        return HttpJson::request($url, null, [], 'GET');
    }

    private static function finnhub(string $key, string $ticker): array
    {
        $r = self::get('https://finnhub.io/api/v1/quote?symbol=' . urlencode($ticker) . '&token=' . urlencode($key));
        $c = isset($r['c']) ? (float)$r['c'] : 0;
        if ($c <= 0) throw new RuntimeException('ไม่พบราคา (ticker อาจผิด หรือ quota หมด)');

        // Ratios are a bonus: a quote without them is still a quote.
        $metric = [];
        try {
            $metric = self::get(
                'https://finnhub.io/api/v1/stock/metric?symbol=' . urlencode($ticker) . '&metric=all&token=' . urlencode($key)
            )['metric'] ?? [];
        } catch (Throwable) {}

        $num = static fn(string $k): ?float => isset($metric[$k]) ? (float)$metric[$k] : null;
        return [
            'price'      => $c,
            'prev_close' => isset($r['pc']) ? (float)$r['pc'] : null,
            'currency'   => null,
            'pe'         => $num('peBasicShare') ?? $num('peTTM'),
            'forward_pe' => $num('peNormalized'),
            'peg'        => $num('pegTTM'),
            'p_fcf'      => $num('pfcfShareTTM'),
            'eps'        => $num('epsBasicShareTTM'),
        ];
    }

    private static function alphaVantage(string $key, string $ticker): array
    {
        $r = self::get('https://www.alphavantage.co/query?function=GLOBAL_QUOTE&symbol=' . urlencode($ticker) . '&apikey=' . urlencode($key));
        $q = $r['Global Quote'] ?? [];
        if (empty($q['05. price'])) throw new RuntimeException('ไม่พบราคา (อาจเกิน rate limit)');

        $ov = [];
        try {
            $ov = self::get('https://www.alphavantage.co/query?function=OVERVIEW&symbol=' . urlencode($ticker) . '&apikey=' . urlencode($key));
        } catch (Throwable) {}

        // Alpha Vantage writes a missing figure as the string "None".
        $num = static fn(string $k): ?float => isset($ov[$k]) && $ov[$k] !== 'None' ? (float)$ov[$k] : null;
        return [
            'price'      => (float)$q['05. price'],
            'prev_close' => isset($q['08. previous close']) ? (float)$q['08. previous close'] : null,
            'currency'   => null,
            'pe'         => $num('PERatio'),
            'forward_pe' => $num('ForwardPE'),
            'peg'        => $num('PEGRatio'),
            'p_fcf'      => null,
            'eps'        => $num('EPS'),
        ];
    }

    /** Financial Modeling Prep: ราคา หุ้นสหรัฐ พร้อม pe/eps เมื่อผู้ให้บริการส่งมา */
    private static function fmp(string $key, string $ticker): array
    {
        $r = self::get(
            STOCK_FMP_BASE . '/stable/quote?symbol=' . urlencode($ticker) . '&apikey=' . urlencode($key)
        );
        // endpoint นี้ตอบเป็นลิสต์ แต่บางรุ่นตอบเป็นออบเจกต์เดียว
        $row = $r[0] ?? $r;
        if (!is_array($row) || empty($row['price'])) {
            throw new RuntimeException('ไม่พบราคา (ticker อาจผิด หรือ quota หมด)');
        }

        $num = static fn(string $k): ?float => isset($row[$k]) && is_numeric($row[$k]) ? (float)$row[$k] : null;
        return [
            'price'      => (float)$row['price'],
            'prev_close' => $num('previousClose'),
            'currency'   => 'USD',
            'pe'         => $num('pe'),
            'eps'        => $num('eps'),
        ];
    }

    /** Alpaca Market Data v2: รับคีย์เป็น KEY_ID:SECRET และรองรับเฉพาะหุ้นสหรัฐ */
    private static function alpaca(string $key, string $ticker): array
    {
        if (str_contains($ticker, '.BK')) {
            throw new RuntimeException('Alpaca รองรับเฉพาะหุ้นสหรัฐ');
        }

        $parts = explode(':', $key, 2);
        if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
            throw new RuntimeException('รูปแบบคีย์ Alpaca ต้องเป็น KEY_ID:SECRET');
        }

        $r = HttpJson::request(
            STOCK_ALPACA_BASE . '/v2/stocks/' . rawurlencode($ticker) . '/snapshot',
            null,
            ['APCA-API-KEY-ID: ' . $parts[0], 'APCA-API-SECRET-KEY: ' . $parts[1]],
            'GET'
        );
        $price = isset($r['latestTrade']['p']) ? (float)$r['latestTrade']['p'] : 0.0;
        if ($price <= 0) $price = isset($r['dailyBar']['c']) ? (float)$r['dailyBar']['c'] : 0.0;
        if ($price <= 0) throw new RuntimeException('ไม่พบราคา (ticker อาจผิด หรือตลาดปิด)');

        return [
            'price'      => $price,
            'prev_close' => isset($r['prevDailyBar']['c']) ? (float)$r['prevDailyBar']['c'] : null,
            'currency'   => 'USD',
        ];
    }

    /** Yahoo Finance: ไม่ต้องใช้คีย์ และรองรับหุ้นไทย (.BK) */
    private static function yahoo(string $ticker): array
    {
        $r = HttpJson::request(
            STOCK_YAHOO_BASE . '/v8/finance/chart/' . rawurlencode($ticker) . '?range=1d&interval=1d',
            null,
            ['User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0 Safari/537.36'],
            'GET'
        );
        $result = $r['chart']['result'][0] ?? null;
        $meta = is_array($result) ? ($result['meta'] ?? []) : [];
        $price = isset($meta['regularMarketPrice']) ? (float)$meta['regularMarketPrice'] : 0.0;
        if ($price <= 0) throw new RuntimeException('ไม่พบราคา (ticker อาจผิด)');

        $prev = $meta['chartPreviousClose'] ?? $meta['previousClose'] ?? null;
        return [
            'price'      => $price,
            'prev_close' => $prev !== null ? (float)$prev : null,
            'currency'   => isset($meta['currency']) ? (string)$meta['currency'] : null,
        ];
    }

    private static function twelveData(string $key, string $ticker): array
    {
        $r = self::get('https://api.twelvedata.com/price?symbol=' . urlencode($ticker) . '&apikey=' . urlencode($key));
        if (empty($r['price'])) throw new RuntimeException('ไม่พบราคา');
        return ['price' => (float)$r['price'], 'prev_close' => null, 'currency' => null];
    }
}
