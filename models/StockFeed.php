<?php
// =====================================================
// models/StockFeed.php — ข่าวหุ้น เอกสาร SEC และข้อมูลเศรษฐกิจ
//
// แหล่งข้อมูลทั้งสี่เป็นทางเลือก: Marketaux (ข่าว), SEC EDGAR (เอกสารบริษัท
// สหรัฐ ไม่ต้องใช้คีย์), FRED (ชุดข้อมูลเศรษฐกิจสหรัฐ) และ BOT (อัตราแลกเปลี่ยน
// USD/THB) ทุกคำตอบถูกแคชสั้นๆ ใน stock_feed_cache ต่อผู้ใช้/ต่อคำค้น
// =====================================================

final class StockFeed
{
    /** อายุแคชของแต่ละแหล่ง (วินาที) */
    private const NEWS_TTL           = 900;
    private const FILINGS_TTL        = 3600;
    private const ECONOMY_TTL        = 3600;
    private const SEC_TICKERS_TTL    = 86400;

    /** ชุดข้อมูล FRED ที่แสดงในแท็บเศรษฐกิจ */
    private const FRED_SERIES = [
        'FEDFUNDS' => ['label' => 'อัตราดอกเบี้ยนโยบายสหรัฐ', 'unit' => '%'],
        'CPIAUCSL' => ['label' => 'ดัชนีราคาผู้บริโภคสหรัฐ', 'unit' => 'ดัชนี'],
        'UNRATE'   => ['label' => 'อัตราการว่างงานสหรัฐ', 'unit' => '%'],
        'DGS10'    => ['label' => 'พันธบัตรรัฐบาลสหรัฐ 10 ปี', 'unit' => '%'],
    ];

    /** ฟอร์ม SEC ที่ต้องการแสดง */
    private const SEC_FORMS = ['10-K', '10-Q', '8-K'];

    // ============================================================
    // MARKETAUX NEWS
    // ============================================================

    /**
     * พาดหัวข่าวล่าสุดของหุ้นในพอร์ตและรายการที่ติดตาม
     * @return array{articles: array, symbols: array}
     */
    public static function news(int $userId): array
    {
        $symbols = self::userTickers($userId);
        if ($symbols === []) return ['articles' => [], 'symbols' => []];

        $key = StockApiKey::get($userId, 'marketaux');
        if ($key === '') throw new RuntimeException('ยังไม่ได้ตั้งค่า API key ของ Marketaux');

        $cacheKey = 'marketaux:news:' . $userId . ':' . md5(implode(',', $symbols));
        return self::cached($cacheKey, self::NEWS_TTL, fn(): array => self::fetchNews($key, $symbols));
    }

    /** เรียก Marketaux แล้วแปลงข่าวให้เหลือเฉพาะฟิลด์ที่หน้าเว็บใช้ */
    private static function fetchNews(string $key, array $symbols): array
    {
        $url = STOCK_MARKETAUX_BASE . '/v1/news/all?' . http_build_query([
            'symbols'   => implode(',', array_slice($symbols, 0, 20)),
            'language'  => 'en',
            'limit'     => 10,
            'api_token' => $key,
        ]);

        $r = HttpJson::request($url, null, [], 'GET', 15);
        $rows = $r['data'] ?? [];
        if (!is_array($rows)) $rows = [];

        $articles = [];
        foreach ($rows as $row) {
            if (!is_array($row)) continue;

            $related  = [];
            $entities = $row['entities'] ?? [];
            if (!is_array($entities)) $entities = [];
            foreach ($entities as $entity) {
                if (is_array($entity) && !empty($entity['symbol'])) {
                    $related[] = strtoupper((string)$entity['symbol']);
                }
            }

            $articles[] = [
                'title'        => (string)($row['title'] ?? ''),
                'url'          => self::safeHttpUrl((string)($row['url'] ?? '')),
                'source'       => (string)($row['source'] ?? ''),
                'published_at' => (string)($row['published_at'] ?? ''),
                'symbols'      => array_values(array_unique($related)),
            ];
        }

        return ['articles' => array_slice($articles, 0, 10), 'symbols' => $symbols];
    }

    // ============================================================
    // SEC EDGAR FILINGS
    // ============================================================

    /**
     * เอกสาร 10-K, 10-Q และ 8-K ล่าสุดของหุ้นสหรัฐในพอร์ต
     * หุ้นไทย (.BK) ไม่มีใน SEC จึงคืนข้อความอธิบายแทนการเรียก API
     */
    public static function filings(int $userId, string $ticker = ''): array
    {
        $usTickers = self::usHoldingTickers($userId);
        $ticker    = strtoupper(trim($ticker));

        if ($ticker !== '' && str_ends_with($ticker, '.BK')) {
            return [
                'us_only' => true,
                'message' => 'SEC รวบรวมเอกสารของบริษัทสหรัฐเท่านั้น หุ้นไทย (.BK) จึงไม่มีข้อมูลใน SEC',
                'tickers' => $usTickers,
                'ticker'  => '',
                'filings' => [],
            ];
        }

        if ($ticker === '') {
            $ticker = $usTickers[0] ?? '';
        } elseif (!in_array($ticker, $usTickers, true)) {
            return [
                'us_only' => false,
                'message' => 'ไม่พบหุ้นสหรัฐตัวนี้ในพอร์ต',
                'tickers' => $usTickers,
                'ticker'  => '',
                'filings' => [],
            ];
        }

        if ($ticker === '') {
            $hasThai = self::hasThaiHolding($userId);
            return [
                'us_only' => $hasThai,
                'message' => $hasThai
                    ? 'SEC รวบรวมเอกสารของบริษัทสหรัฐเท่านั้น หุ้นไทย (.BK) จึงไม่มีข้อมูลใน SEC'
                    : 'ยังไม่มีหุ้นสหรัฐในพอร์ต SEC จึงยังไม่มีเอกสารให้แสดง',
                'tickers' => [],
                'ticker'  => '',
                'filings' => [],
            ];
        }

        $filings = self::cached(
            'sec:filings:' . $userId . ':' . $ticker,
            self::FILINGS_TTL,
            fn(): array => self::fetchFilingsForTicker($ticker)
        );

        return [
            'us_only' => false,
            'message' => '',
            'tickers' => $usTickers,
            'ticker'  => $ticker,
            'filings' => $filings,
        ];
    }

    /** ticker สหรัฐจากพอร์ตปัจจุบัน (ตัด .BK และตลาด SET ออก) */
    private static function usHoldingTickers(int $userId): array
    {
        $out = [];
        foreach (Stock::portfolioForUser($userId)['holdings'] as $holding) {
            $ticker = strtoupper((string)($holding['ticker'] ?? ''));
            $market = (string)($holding['market'] ?? '');
            if ($ticker !== '' && !str_ends_with($ticker, '.BK') && $market !== 'SET') {
                $out[] = $ticker;
            }
        }
        return array_values(array_unique($out));
    }

    /** พอร์ตมีหุ้นไทย (.BK/SET) หรือไม่ ใช้เลือกข้อความบอกว่า SEC ครอบคลุมเฉพาะสหรัฐ */
    private static function hasThaiHolding(int $userId): bool
    {
        foreach (Stock::portfolioForUser($userId)['holdings'] as $holding) {
            $ticker = strtoupper((string)($holding['ticker'] ?? ''));
            if (str_ends_with($ticker, '.BK') || ($holding['market'] ?? '') === 'SET') return true;
        }
        return false;
    }

    /** โหลดเอกสารล่าสุดของ ticker หนึ่งจาก submissions ของ SEC */
    private static function fetchFilingsForTicker(string $ticker): array
    {
        $map = self::tickerMap();
        if (!isset($map[$ticker])) {
            throw new RuntimeException('SEC ไม่พบ CIK ของ ' . $ticker);
        }

        $cik = str_pad((string)(int)$map[$ticker], 10, '0', STR_PAD_LEFT);
        $r = HttpJson::request(
            STOCK_SEC_SUBMISSIONS_BASE . '/submissions/CIK' . $cik . '.json',
            null,
            ['User-Agent: ' . SEC_USER_AGENT],
            'GET',
            20
        );

        $recent = $r['filings']['recent'] ?? [];
        if (!is_array($recent)) $recent = [];
        $forms  = is_array($recent['form'] ?? null) ? $recent['form'] : [];
        $out    = [];

        foreach ($forms as $i => $form) {
            $form = strtoupper((string)$form);
            if (!in_array($form, self::SEC_FORMS, true)) continue;

            $accession = (string)($recent['accessionNumber'][$i] ?? '');
            $document  = (string)($recent['primaryDocument'][$i] ?? '');
            $url       = '';
            if ($accession !== '' && $document !== '') {
                $url = self::safeHttpUrl(
                    STOCK_SEC_ARCHIVE_BASE . '/Archives/edgar/data/' . (int)$cik
                    . '/' . str_replace('-', '', $accession) . '/' . rawurlencode($document)
                );
            }

            $out[] = [
                'form'      => $form,
                'filed_at'  => (string)($recent['filingDate'][$i] ?? ''),
                'period'    => (string)($recent['reportDate'][$i] ?? ''),
                'url'       => $url,
                'accession' => $accession,
            ];

            if (count($out) >= 15) break;
        }

        return $out;
    }

    /**
     * แผนที่ ticker → CIK จาก company_tickers.json ของ SEC
     * แคชไว้อย่างน้อยหนึ่งวันเพราะไฟล์นี้เปลี่ยนไม่บ่อย
     */
    private static function tickerMap(): array
    {
        return self::cached('sec:company_tickers', self::SEC_TICKERS_TTL, function (): array {
            $r = HttpJson::request(
                STOCK_SEC_TICKERS_BASE . '/files/company_tickers.json',
                null,
                ['User-Agent: ' . SEC_USER_AGENT],
                'GET',
                15
            );

            $map = [];
            foreach ($r as $row) {
                if (!is_array($row) || empty($row['ticker']) || !isset($row['cik_str'])) continue;
                $map[strtoupper((string)$row['ticker'])] = (string)$row['cik_str'];
            }
            if ($map === []) throw new RuntimeException('SEC ตอบกลับรายชื่อบริษัทว่างเปล่า');
            return $map;
        });
    }

    // ============================================================
    // FRED + BOT (แท็บเศรษฐกิจ)
    // ============================================================

    /**
     * ค่าล่าสุดของ FRED และอัตรา USD/THB จาก BOT
     * แต่ละแหล่งมี needs_key ของตัวเองเพื่อให้หน้าเว็บบอกได้ว่าขาดคีย์ใด
     */
    public static function economy(int $userId): array
    {
        $out = [
            'fred' => ['needs_key' => true, 'cards' => [], 'error' => null],
            'bot'  => [
                'needs_key'   => true,
                'rate'        => null,
                'date'        => null,
                'policy_rate' => null,
                'policy_date' => null,
                'error'       => null,
            ],
        ];

        $fredKey = StockApiKey::get($userId, 'fred');
        if ($fredKey !== '') {
            try {
                $fred = self::cached(
                    'fred:economy:' . $userId,
                    self::ECONOMY_TTL,
                    fn(): array => self::fetchFred($fredKey)
                );
                $out['fred'] = ['needs_key' => false] + $fred;
            } catch (Throwable $e) {
                $out['fred']['needs_key'] = false;
                $out['fred']['error']     = $e->getMessage();
            }
        }

        $botKey = StockApiKey::get($userId, 'bot');
        if ($botKey !== '') {
            try {
                $bot = self::cached(
                    'bot:economy:' . $userId,
                    self::ECONOMY_TTL,
                    fn(): array => self::fetchBot($botKey)
                );
                $out['bot'] = ['needs_key' => false] + $bot + ['error' => null];
            } catch (Throwable $e) {
                $out['bot']['needs_key'] = false;
                $out['bot']['error']     = $e->getMessage();
            }
        }

        return $out;
    }

    /** ดึงค่าล่าสุดของทุกชุดข้อมูล FRED; ชุดที่ล้มไม่ทำให้ชุดอื่นหาย */
    private static function fetchFred(string $key): array
    {
        $cards  = [];
        $errors = [];

        foreach (self::FRED_SERIES as $seriesId => $meta) {
            try {
                $cards[] = self::fredSeries($key, $seriesId, $meta['label'], $meta['unit']);
            } catch (Throwable $e) {
                $errors[] = $seriesId . ': ' . $e->getMessage();
            }
        }

        return ['cards' => $cards, 'error' => $errors === [] ? null : implode(' · ', $errors)];
    }

    /** ค่าล่าสุดและการเปลี่ยนแปลงจากค่าก่อนหน้าของ FRED หนึ่งชุด */
    private static function fredSeries(string $key, string $seriesId, string $label, string $unit): array
    {
        $url = STOCK_FRED_BASE . '/fred/series/observations?' . http_build_query([
            'series_id'  => $seriesId,
            'api_key'    => $key,
            'file_type'  => 'json',
            'sort_order' => 'desc',
            'limit'      => 2,
        ]);

        $r      = HttpJson::request($url, null, [], 'GET', 15);
        $rows   = $r['observations'] ?? [];
        if (!is_array($rows)) $rows = [];
        $values = [];
        foreach ($rows as $row) {
            if (!is_array($row)) continue;
            $value = $row['value'] ?? '.';
            if ($value === '.' || $value === '' || !is_numeric($value)) continue;
            $values[] = ['date' => (string)($row['date'] ?? ''), 'value' => (float)$value];
        }

        if ($values === []) throw new RuntimeException('ไม่มีค่าล่าสุด');

        $latest   = $values[0];
        $previous = $values[1] ?? null;
        return [
            'id'       => $seriesId,
            'label'    => $label,
            'value'    => $latest['value'],
            'previous' => $previous['value'] ?? null,
            'change'   => $previous !== null ? round($latest['value'] - $previous['value'], 4) : null,
            'date'     => $latest['date'],
            'unit'     => $unit,
        ];
    }

    /** อัตราแลกเปลี่ยน USD/THB เฉลี่ยล่าสุด และอัตราดอกเบี้ยนโยบายถ้ามี */
    private static function fetchBot(string $key): array
    {
        $url = STOCK_BOT_BASE . '/bot/public/Stat-ExchangeRate/v2/DAILY_AVG_EXG_RATE/?' . http_build_query([
            'start_period' => date('Y-m-d', strtotime('-30 days')),
            'end_period'   => date('Y-m-d'),
            'currency'     => 'USD',
        ]);

        $r      = HttpJson::request($url, null, ['X-IBM-Client-Id: ' . $key], 'GET', 15);
        $result = is_array($r['result'] ?? null) ? $r['result'] : [];
        $data   = is_array($result['data'] ?? null) ? $result['data'] : [];
        $rows   = $data['data_detail'] ?? [];
        if (!is_array($rows)) $rows = [];

        $latest = null;
        foreach ($rows as $row) {
            if (!is_array($row)) continue;
            if (strtoupper((string)($row['currency_id'] ?? '')) !== 'USD') continue;
            $period = (string)($row['period'] ?? '');
            if ($latest === null || strcmp($period, (string)($latest['period'] ?? '')) > 0) {
                $latest = $row;
            }
        }

        if ($latest === null) throw new RuntimeException('ไม่พบอัตราแลกเปลี่ยน USD/THB');

        $rate = $latest['mid_rate'] ?? null;
        if (!is_numeric($rate)) {
            // บางชุดข้อมูลไม่มี mid_rate: ใช้ค่าเฉลี่ยของราคาซื้อและราคาขายแทน
            $buy  = $latest['buying'] ?? $latest['buying_sight'] ?? null;
            $sell = $latest['selling'] ?? null;
            $rate = (is_numeric($buy) && is_numeric($sell)) ? ((float)$buy + (float)$sell) / 2 : null;
        }
        if (!is_numeric($rate) || (float)$rate <= 0) {
            throw new RuntimeException('อัตราแลกเปลี่ยน USD/THB ไม่ถูกต้อง');
        }

        $policy = self::fetchBotPolicyRate($key);
        return [
            'rate'        => (float)$rate,
            'date'        => (string)($latest['period'] ?? ''),
            'policy_rate' => $policy['rate'] ?? null,
            'policy_date' => $policy['date'] ?? null,
        ];
    }

    /** อัตราดอกเบี้ยนโยบายของ BOT — ถ้า endpoint นี้ใช้ไม่ได้ก็ปล่อยว่างไว้ ไม่ทำให้ทั้งแท็บล้ม */
    private static function fetchBotPolicyRate(string $key): array
    {
        try {
            $r = HttpJson::request(
                STOCK_BOT_BASE . '/bot/public/Stat-InterestRate/v2/PolicyRate/',
                null,
                ['X-IBM-Client-Id: ' . $key],
                'GET',
                10
            );

            $result = is_array($r['result'] ?? null) ? $r['result'] : [];
            $data   = is_array($result['data'] ?? null) ? $result['data'] : [];
            $rows   = $data['data_detail'] ?? [];
            if (!is_array($rows)) return [];

            $latest = null;
            foreach ($rows as $row) {
                if (!is_array($row)) continue;
                $rate = $row['rate'] ?? $row['policy_rate'] ?? null;
                if (!is_numeric($rate)) continue;
                $period = (string)($row['period'] ?? '');
                if ($latest === null || strcmp($period, $latest['period']) > 0) {
                    $latest = ['period' => $period, 'rate' => (float)$rate];
                }
            }

            return $latest === null ? [] : ['rate' => $latest['rate'], 'date' => $latest['period']];
        } catch (Throwable) {
            return [];
        }
    }

    // ============================================================
    // KEY TEST + SHARED HELPERS
    // ============================================================

    /** ทดสอบคีย์ของแหล่งข้อมูลที่ไม่ใช่ราคา แล้วคืนข้อความสั้นๆ ให้หน้าตั้งค่า */
    public static function testProvider(string $provider, string $key): string
    {
        if ($provider === 'marketaux') {
            $articles = self::fetchNews($key, ['AAPL'])['articles'];
            return 'ใช้งานได้ · พบข่าว AAPL ' . count($articles) . ' รายการ';
        }
        if ($provider === 'fred') {
            $fred = self::fetchFred($key);
            if ($fred['cards'] === []) {
                throw new RuntimeException((string)($fred['error'] ?? 'ไม่พบข้อมูลจาก FRED'));
            }
            return 'ใช้งานได้ · ได้ข้อมูล ' . count($fred['cards']) . '/4 ชุด';
        }
        if ($provider === 'bot') {
            $bot = self::fetchBot($key);
            return 'ใช้งานได้ · USD/THB = ' . $bot['rate'];
        }
        throw new RuntimeException('Provider ไม่รองรับ');
    }

    /** ticker ทั้งหมดจากพอร์ตและรายการที่ติดตาม (ไม่ซ้ำ) */
    private static function userTickers(int $userId): array
    {
        $tickers = array_merge(
            array_column(Stock::portfolioForUser($userId)['holdings'], 'ticker'),
            array_column(Stock::getWatchlistsForUser($userId), 'ticker')
        );
        $tickers = array_map(static fn(mixed $t): string => strtoupper((string)$t), $tickers);
        return array_values(array_unique(array_filter($tickers)));
    }

    /** รับเฉพาะ URL http/https เพื่อไม่ให้ลิงก์จากภายนอกพาไป javascript: ได้ */
    private static function safeHttpUrl(string $url): string
    {
        $scheme = strtolower((string)parse_url($url, PHP_URL_SCHEME));
        return in_array($scheme, ['http', 'https'], true) ? $url : '';
    }

    /**
     * อ่านแคชที่ยังไม่หมดอายุ; ถ้าหมดอายุให้เรียก $fetch แล้วเขียนทับ
     * ถ้า $fetch ล้มแต่ยังมีของเก่าอยู่ ใช้ของเก่าแทนการทำให้หน้าล้ม
     * @param callable(): array $fetch
     */
    private static function cached(string $cacheKey, int $ttl, callable $fetch): array
    {
        $row = DB::run(
            'SELECT payload, fetched_at FROM stock_feed_cache WHERE cache_key = ?',
            [$cacheKey]
        )->fetch();

        $stale = null;
        if ($row !== false) {
            $decoded = json_decode((string)$row['payload'], true);
            if (is_array($decoded)) {
                $stale = $decoded;
                if ($row['fetched_at'] && (time() - strtotime((string)$row['fetched_at'])) < $ttl) {
                    return $stale;
                }
            }
        }

        try {
            $data = $fetch();
            DB::run(
                'INSERT INTO stock_feed_cache (cache_key, payload) VALUES (?, ?)
                 ON DUPLICATE KEY UPDATE payload = VALUES(payload), fetched_at = CURRENT_TIMESTAMP',
                [$cacheKey, json_encode($data, JSON_UNESCAPED_UNICODE)]
            );
            return $data;
        } catch (Throwable $e) {
            if ($stale !== null) return $stale;
            throw $e;
        }
    }
}
