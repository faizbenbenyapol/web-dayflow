<?php
// =====================================================
// models/ProjectDocument.php — ใบเสนอราคาและใบแจ้งหนี้ของโปรเจกต์บัญชี
// (โปรเจกต์ v2 เฟส P3: REQ-F6–F11, EDGE-F1–F4)
//
// กฎเงิน (สเปกหัวข้อ 6): ทุกบรรทัดคำนวณแล้วปัดครึ่งขึ้น (half-up) ที่ระดับบรรทัด
// VAT คำนวณจากยอดรวมหลังส่วนลด หัก ณ ที่จ่ายคำนวณจากยอดก่อน VAT
// ยอดรับสุทธิ (net_total) = ยอดรวม VAT แล้ว − หัก ณ ที่จ่าย คือเงินที่เรียกเก็บจริง
// เลขเอกสาร QT-2569-0001 / INV-2569-0001 รันต่อโปรเจกต์-ชนิด-ปีพ.ศ. ของวันที่
// ออกเอกสาร (EDGE-F4) ออกใน lock ของโปรเจกต์จึงไม่ซ้ำแม้สองคนกดพร้อมกัน (EDGE-F1)
// เอกสารที่ออกแล้วลบไม่ได้ ทำได้แค่ยกเลิก และแก้ได้เฉพาะหมายเหตุ/วันครบกำหนด
// (EDGE-F2) เลขไม่ถูกใช้ซ้ำแม้ยกเลิก
// =====================================================

// ProjectColumnException อยู่ใน ProjectColumn.php autoloader หาจากชื่อคลาสไม่เจอ จึงต้องโหลดเอง
require_once __DIR__ . '/ProjectColumn.php';
require_once __DIR__ . '/ProjectCampaign.php';

class ProjectDocument
{
    /** จำนวนรายการสินค้า/บริการสูงสุดต่อเอกสาร */
    public const MAX_ITEMS = 50;

    /** ชนิดเอกสารและคำนำหน้าเลข (REQ-F7) */
    public const TYPE_PREFIX = ['quotation' => 'QT', 'invoice' => 'INV'];

    /** ชื่อภาษาไทยของชนิดเอกสาร */
    public const TYPE_LABELS = ['quotation' => 'ใบเสนอราคา', 'invoice' => 'ใบแจ้งหนี้'];

    /** สถานะที่เก็บจริง ส่วน ชำระบางส่วน/ชำระแล้ว/เกินกำหนด คำนวณจากการรับเงิน */
    public const STATES = ['draft', 'issued', 'sent', 'cancelled'];

    /** ตัวเลขไทยสำหรับยอดเป็นตัวอักษร */
    private const THAI_DIGITS = ['', 'หนึ่ง', 'สอง', 'สาม', 'สี่', 'ห้า', 'หก', 'เจ็ด', 'แปด', 'เก้า'];

    /** ตำแหน่งหลักภายในกลุ่มหกหลัก */
    private const THAI_PLACES = ['', 'สิบ', 'ร้อย', 'พัน', 'หมื่น', 'แสน'];

    /* ── คำนวณเงิน (หัวข้อ 6 ของสเปก) ── */

    /**
     * ยอดบรรทัด = จำนวน × ราคา − ส่วนลด ปัดครึ่งขึ้น 2 ตำแหน่งที่ระดับบรรทัด
     *
     * @param string $quantity จำนวน (DECIMAL 10,2)
     * @param string $unitPrice ราคาต่อหน่วย
     * @param string $discount ส่วนลดบรรทัด (จำนวนเงิน)
     * @return string ยอดบรรทัดรูปแบบ "0.00"
     * @throws ProjectColumnException 422 เมื่อส่วนลดมากกว่ายอดบรรทัด
     */
    public static function lineTotal(string $quantity, string $unitPrice, string $discount): string
    {
        $gross = round((float)$quantity * (float)$unitPrice, 2, PHP_ROUND_HALF_UP);
        if ($discount < 0 || $discount > $gross) {
            throw new ProjectColumnException(422, 'ส่วนลดต่อบรรทัดต้องไม่เกินยอดของบรรทัด');
        }
        return (string)number_format(round($gross - (float)$discount, 2, PHP_ROUND_HALF_UP), 2, '.', '');
    }

    /**
     * คำนวณยอดของเอกสารทั้งฉบับจากรายการและโหมด VAT/หัก ณ ที่จ่าย
     *
     * @param list<array{quantity: string, unit_price: string, line_discount: string, line_total: string}> $items รายการที่ตรวจแล้ว
     * @param string $vatMode none/excluded/included
     * @param string $whtRate 0/1/2/3/5
     * @return array{subtotal: string, vat: string, withholding: string, net_total: string}
     */
    public static function computeTotals(array $items, string $vatMode, string $whtRate): array
    {
        $gross = 0.0;
        foreach ($items as $item) {
            $gross += (float)$item['line_total'];
        }
        $gross = round($gross, 2, PHP_ROUND_HALF_UP);

        if ($vatMode === 'included') {
            // ราคาบรรทัดรวม VAT อยู่แล้ว: ยอดก่อน VAT = ยอดรวม × 100/107 ปัดครึ่งขึ้น
            // VAT = ยอดรวม − ยอดก่อน VAT จึงได้ผลรวมตรงเป๊ะไม่ติดเศษ
            $base = round($gross * 100 / 107, 2, PHP_ROUND_HALF_UP);
            $vat = round($gross - $base, 2, PHP_ROUND_HALF_UP);
        } elseif ($vatMode === 'excluded') {
            $base = $gross;
            $vat = round($gross * 0.07, 2, PHP_ROUND_HALF_UP);
        } else {
            $base = $gross;
            $vat = 0.0;
        }

        // หัก ณ ที่จ่ายคำนวณจากยอดก่อน VAT (กฎหัวข้อ 6 ของสเปก)
        // ยอดรับสุทธิ = ยอดก่อน VAT + VAT − หัก ณ ที่จ่าย (โหมด included และ none
        // ยอดก่อน VAT + VAT เท่ากับยอดรวมอยู่แล้ว จึงไม่บวกซ้ำ)
        $withholding = round($base * ((int)$whtRate / 100), 2, PHP_ROUND_HALF_UP);
        $net = round($base + $vat - $withholding, 2, PHP_ROUND_HALF_UP);

        return [
            'subtotal' => (string)number_format($base, 2, '.', ''),
            'vat' => (string)number_format($vat, 2, '.', ''),
            'withholding' => (string)number_format($withholding, 2, '.', ''),
            'net_total' => (string)number_format($net, 2, '.', ''),
        ];
    }

    /**
     * ยอดเป็นตัวอักษรไทย (REQ-F6) เช่น "1505.25" → "หนึ่งพันห้าร้อยห้าบาทยี่สิบห้าสตางค์"
     * กฎเอ็ด: เลข 1 หลักหน่วยอ่านว่า "เอ็ด" เมื่อไม่ได้อยู่หน้าสุดของการอ่าน —
     * มีหลักสูงกว่าในกลุ่มเดียวกัน (สิบเอ็ด ยี่สิบเอ็ด ร้อยเอ็ด) หรือมีกลุ่มล้าน
     * ที่อ่านไปแล้ว (สิบเอ็ดล้าน หนึ่งล้านเอ็ด) เว้นแต่ทั้งยอดเท่ากับ 1 อ่านว่า "หนึ่ง"
     *
     * @param string $amount จำนวนเงินรูปแบบ "0.00"
     * @return string ยอดเป็นตัวอักษรไทย
     */
    public static function bahtText(string $amount): string
    {
        [$intPart, $decPart] = array_pad(explode('.', $amount, 2), 2, '0');
        $baht = (int)$intPart;
        $satang = (int)substr(str_pad($decPart, 2, '0'), 0, 2);

        if ($baht === 0 && $satang === 0) {
            return 'ศูนย์บาทถ้วน';
        }
        $words = '';
        if ($baht > 0) {
            $words .= self::thaiIntToWords($baht) . 'บาท';
        }
        if ($satang > 0) {
            $words .= self::thaiIntToWords($satang) . 'สตางค์';
        } elseif ($baht > 0) {
            $words .= 'ถ้วน';
        }
        return $words;
    }

    /**
     * อ่านจำนวนเต็มเป็นคำไทย กลุ่มละ 6 หลัก คั่นด้วย "ล้าน"
     *
     * @param int $number จำนวนเต็มบวก
     */
    private static function thaiIntToWords(int $number): string
    {
        $millions = [];
        while ($number > 0) {
            $millions[] = $number % 1000000;
            $number = intdiv($number, 1000000);
        }
        $wholeOverOne = count($millions) > 1 || $millions[0] > 1;
        $parts = [];
        $spokenAbove = false; // มีกลุ่มล้านที่ไม่ใช่ศูนย์อ่านไปแล้ว (กลุ่มสูงกว่ากลุ่มปัจจุบัน)
        for ($i = count($millions) - 1; $i >= 0; $i--) {
            $group = $millions[$i];
            if ($group === 0) {
                continue; // เช่น 1,000,000: กลุ่มหน่วยว่าง อ่านแค่ "หนึ่งล้าน"
            }
            $digits = array_map('intval', str_split(str_pad((string)$group, 6, '0', STR_PAD_LEFT)));
            $word = '';
            for ($j = 0; $j < 6; $j++) {
                $d = $digits[$j];
                if ($d === 0) continue;
                $place = 5 - $j;
                if ($place === 1) {
                    $word .= $d === 1 ? 'สิบ' : ($d === 2 ? 'ยี่สิบ' : self::THAI_DIGITS[$d] . 'สิบ');
                } elseif ($place === 0) {
                    // เอ็ด: หน่วย 1 ที่มีหลักสูงก่อนหน้าในกลุ่มเดียวกัน (สิบเอ็ดล้าน)
                    // หรือมีกลุ่มล้านอ่านไปแล้ว (หนึ่งล้านเอ็ด) — 1 เดี่ยวอ่าน "หนึ่ง"
                    $isUnitsOfWhole = $group >= 10 || $spokenAbove;
                    $word .= ($d === 1 && $isUnitsOfWhole && $wholeOverOne) ? 'เอ็ด' : self::THAI_DIGITS[$d];
                } else {
                    $word .= self::THAI_DIGITS[$d] . self::THAI_PLACES[$place];
                }
            }
            $parts[] = $word . ($i > 0 ? 'ล้าน' : '');
            $spokenAbove = true;
        }
        return implode('', $parts);
    }

    /* ── อ่านเอกสาร ── */

    /**
     * เอกสารทั้งหมดของโปรเจกต์ พร้อมรายการ การรับเงิน และสถานะที่คำนวณ
     * (ชำระบางส่วน/ชำระแล้ว/เกินกำหนดคำนวณจากการรับเงินและวันครบกำหนด — REQ-F9)
     *
     * @param int $projectId รหัสโปรเจกต์
     * @param int|null $onlyId เจาะจงเอกสารใบเดียว (ใช้กับ findShaped)
     * @return list<array<string, mixed>>
     */
    public static function listForProject(int $projectId, ?int $onlyId = null): array
    {
        $sql = "SELECT d.*, v.name AS contact_name,
                    COALESCE(NULLIF(u1.display_name, ''), u1.username, 'ผู้ใช้ที่ลบแล้ว') AS created_by_name,
                    COALESCE(NULLIF(u2.display_name, ''), u2.username, 'ผู้ใช้ที่ลบแล้ว') AS issued_by_name,
                    (SELECT COALESCE(SUM(p.amount), 0) FROM project_document_payments p WHERE p.document_id = d.id) AS paid_amount
             FROM project_documents d
             LEFT JOIN project_contacts v ON v.id = d.contact_id
             LEFT JOIN users u1 ON u1.id = d.created_by
             LEFT JOIN users u2 ON u2.id = d.issued_by
             WHERE d.project_id = ?";
        $params = [$projectId];
        if ($onlyId !== null) {
            $sql .= ' AND d.id = ?';
            $params[] = $onlyId;
        }
        $sql .= ' ORDER BY d.created_at DESC, d.id DESC';
        $rows = DB::run($sql, $params)->fetchAll();

        $documents = [];
        foreach ($rows as $row) {
            $id = (int)$row['id'];
            $documents[] = self::shapeDocument($row, self::itemsOf($id), self::paymentsOf($id));
        }
        return $documents;
    }

    /**
     * เอกสารใบเดียวแบบ payload เดียวกับ listForProject (ใช้กับหน้าพิมพ์
     * จะได้ไม่ต้องโหลดเอกสารทั้งโปรเจกต์)
     *
     * @param int $projectId รหัสโปรเจกต์
     * @param int $id รหัสเอกสาร
     * @return array<string, mixed>|null payload เอกสาร หรือ null เมื่อไม่พบ
     */
    public static function findShaped(int $projectId, int $id): ?array
    {
        $found = self::listForProject($projectId, $id);
        return $found[0] ?? null;
    }

    /**
     * จัดรูปแถวเอกสาร + คำนวณสถานะที่ผู้ใช้เห็น
     *
     * @param array<string, mixed> $row แถวจากฐานข้อมูล
     * @param list<array<string, mixed>> $items รายการเอกสาร
     * @param list<array<string, mixed>> $payments การรับเงิน
     * @return array<string, mixed>
     */
    private static function shapeDocument(array $row, array $items, array $payments): array
    {
        $paid = 0.0;
        foreach ($payments as $payment) {
            $paid += (float)$payment['amount'];
        }
        $paid = round($paid, 2, PHP_ROUND_HALF_UP);
        $net = $row['net_total'] === null ? null : (float)$row['net_total'];
        $state = (string)$row['state'];

        // สถานะที่ผู้ใช้เห็น (REQ-F9): ยกเลิก > ชำระแล้ว > เกินกำหนด > ชำระบางส่วน > ส่งแล้ว > ออกแล้ว > ร่าง
        $today = date('Y-m-d');
        $computed = $state;
        if ($state === 'issued' || $state === 'sent') {
            if ($net !== null && $paid >= $net) {
                $computed = 'paid';
            } elseif ($row['due_date'] !== null && (string)$row['due_date'] < $today) {
                $computed = 'overdue';
            } elseif ($paid > 0) {
                $computed = 'partial';
            } elseif ($state === 'sent') {
                $computed = 'sent';
            }
        }

        return [
            'id' => (int)$row['id'],
            'doc_type' => (string)$row['doc_type'],
            'doc_number' => $row['doc_number'] === null ? null : (string)$row['doc_number'],
            'state' => $state,
            'computed_status' => $computed,
            'contact_id' => $row['contact_id'] === null ? null : (int)$row['contact_id'],
            'contact_name' => $row['contact_name'] === null ? null : (string)$row['contact_name'],
            'issue_date' => $row['issue_date'] === null ? null : (string)$row['issue_date'],
            'due_date' => $row['due_date'] === null ? null : (string)$row['due_date'],
            'vat_mode' => (string)$row['vat_mode'],
            'withholding_rate' => (string)$row['withholding_rate'],
            'note' => $row['note'] === null ? null : (string)$row['note'],
            'subtotal' => $row['subtotal'] === null ? null : (string)$row['subtotal'],
            'vat' => $row['vat'] === null ? null : (string)$row['vat'],
            'withholding' => $row['withholding'] === null ? null : (string)$row['withholding'],
            'net_total' => $row['net_total'] === null ? null : (string)$row['net_total'],
            'paid_amount' => (string)number_format($paid, 2, '.', ''),
            'outstanding' => $net === null ? null : (string)number_format(max($net - $paid, 0), 2, '.', ''),
            'quotation_id' => $row['quotation_id'] === null ? null : (int)$row['quotation_id'],
            'quotation_number' => null,
            'created_by_name' => $row['created_by_name'] === null ? null : (string)$row['created_by_name'],
            'issued_by_name' => $row['issued_by_name'] === null ? null : (string)$row['issued_by_name'],
            'created_at' => (string)$row['created_at'],
            'items' => $items,
            'payments' => $payments,
        ];
    }

    /**
     * รายการสินค้า/บริการของเอกสารหนึ่ง
     *
     * @param int $documentId รหัสเอกสาร
     * @return list<array<string, mixed>>
     */
    private static function itemsOf(int $documentId): array
    {
        $rows = DB::run(
            'SELECT id, description, quantity, unit_price, line_discount, line_total, sort
             FROM project_document_items WHERE document_id = ? ORDER BY sort, id',
            [$documentId]
        )->fetchAll();

        return array_map(static fn(array $row): array => [
            'id' => (int)$row['id'],
            'description' => (string)$row['description'],
            'quantity' => (string)$row['quantity'],
            'unit_price' => (string)$row['unit_price'],
            'line_discount' => (string)$row['line_discount'],
            'line_total' => (string)$row['line_total'],
            'sort' => (int)$row['sort'],
        ], $rows);
    }

    /**
     * การรับเงินทั้งหมดของเอกสารหนึ่ง
     *
     * @param int $documentId รหัสเอกสาร
     * @return list<array<string, mixed>>
     */
    private static function paymentsOf(int $documentId): array
    {
        $rows = DB::run(
            "SELECT p.id, p.amount, p.created_at, p.finance_entry_id,
                    COALESCE(NULLIF(u.display_name, ''), u.username, 'ผู้ใช้ที่ลบแล้ว') AS received_by_name
             FROM project_document_payments p
             LEFT JOIN users u ON u.id = p.received_by
             WHERE p.document_id = ?
             ORDER BY p.created_at ASC, p.id ASC",
            [$documentId]
        )->fetchAll();

        return array_map(static fn(array $row): array => [
            'id' => (int)$row['id'],
            'amount' => (string)$row['amount'],
            'finance_entry_id' => $row['finance_entry_id'] === null ? null : (int)$row['finance_entry_id'],
            'received_by_name' => $row['received_by_name'] === null ? null : (string)$row['received_by_name'],
            'created_at' => (string)$row['created_at'],
        ], $rows);
    }

    /**
     * เอกสารหนึ่งของโปรเจกต์ (ไม่ตรวจสิทธิ์ ผู้เรียกตรวจเอง)
     *
     * @param int $projectId รหัสโปรเจกต์
     * @param int $id รหัสเอกสาร
     * @return array<string, mixed>|null แถวจากฐานข้อมูล
     */
    public static function find(int $projectId, int $id): ?array
    {
        return DB::run(
            'SELECT * FROM project_documents WHERE id = ? AND project_id = ?',
            [$id, $projectId]
        )->fetch() ?: null;
    }

    /* ── ตรวจข้อมูล ── */

    /**
     * ตรวจชนิดเอกสาร: quotation หรือ invoice
     *
     * @param mixed $raw ค่าที่ client ส่งมา
     * @return string ชนิดที่ตรวจแล้ว
     * @throws ProjectColumnException 422 เมื่อไม่รู้จัก
     */
    private static function checkedType(mixed $raw): string
    {
        if (!is_string($raw) || !isset(self::TYPE_PREFIX[$raw])) {
            throw new ProjectColumnException(422, 'ชนิดเอกสารไม่ถูกต้อง');
        }
        return $raw;
    }

    /**
     * ตรวจโหมด VAT: none (ไม่มี) / excluded (แยก) / included (รวม)
     *
     * @param mixed $raw ค่าที่ client ส่งมา
     * @return string โหมดที่ตรวจแล้ว
     * @throws ProjectColumnException 422 เมื่อไม่รู้จัก
     */
    private static function checkedVatMode(mixed $raw): string
    {
        if (!is_string($raw) || !in_array($raw, ['none', 'excluded', 'included'], true)) {
            throw new ProjectColumnException(422, 'โหมด VAT ไม่ถูกต้อง');
        }
        return $raw;
    }

    /**
     * ตรวจอัตราหัก ณ ที่จ่าย: 0/1/2/3/5 เปอร์เซ็นต์เท่านั้น (REQ-F6)
     *
     * @param mixed $raw ค่าที่ client ส่งมา
     * @return string อัตราที่ตรวจแล้ว
     * @throws ProjectColumnException 422 เมื่อไม่ใช่อัตราที่รับ
     */
    private static function checkedWithholdingRate(mixed $raw): string
    {
        $rate = is_int($raw) ? (string)$raw : (is_string($raw) ? trim($raw) : '');
        if (!in_array($rate, ['0', '1', '2', '3', '5'], true)) {
            throw new ProjectColumnException(422, 'อัตราหัก ณ ที่จ่ายรับเฉพาะ 1 2 3 5 เปอร์เซ็นต์');
        }
        return $rate;
    }

    /**
     * ตรวจวันที่: ค่าว่างเป็น NULL ค่าอื่นต้องเป็น Y-m-d จริง
     *
     * @param mixed $raw ค่าที่ client ส่งมา
     * @param string $label ชื่อช่องในข้อความผิดพลาด
     * @return string|null วันที่ หรือ NULL
     * @throws ProjectColumnException 422 เมื่อรูปแบบผิด
     */
    private static function checkedDate(mixed $raw, string $label): ?string
    {
        if ($raw === null) return null;
        if (!is_string($raw)) {
            throw new ProjectColumnException(422, $label . 'ไม่ถูกต้อง');
        }
        $date = trim($raw);
        if ($date === '') return null;
        $parsed = DateTime::createFromFormat('Y-m-d', $date);
        if (!$parsed || $parsed->format('Y-m-d') !== $date) {
            throw new ProjectColumnException(422, $label . 'ไม่ถูกต้อง');
        }
        return $date;
    }

    /**
     * ตรวจรายการสินค้า/บริการทั้งชุด: คำนวณยอดบรรทัดแล้วปัดครึ่งขึ้นที่ระดับบรรทัด
     *
     * @param mixed $rawItems รายการจาก client
     * @return list<array{description: string, quantity: string, unit_price: string, line_discount: string, line_total: string}>
     * @throws ProjectColumnException 422 เมื่อว่าง/เกินจำนวน/ค่าผิดกฎ
     */
    private static function checkedItems(mixed $rawItems): array
    {
        if (!is_array($rawItems) || $rawItems === []) {
            throw new ProjectColumnException(422, 'เอกสารต้องมีรายการสินค้า/บริการอย่างน้อยหนึ่งบรรทัด');
        }
        if (count($rawItems) > self::MAX_ITEMS) {
            throw new ProjectColumnException(422, 'รายการต่อเอกสารมีได้ไม่เกิน ' . self::MAX_ITEMS . ' บรรทัด');
        }
        $items = [];
        foreach ($rawItems as $index => $raw) {
            if (!is_array($raw)) {
                throw new ProjectColumnException(422, 'ข้อมูลรายการไม่ถูกต้อง');
            }
            $description = isset($raw['description']) && is_string($raw['description'])
                ? trim(str_replace("\xC2\xA0", ' ', $raw['description'])) : '';
            if ($description === '') {
                throw new ProjectColumnException(422, 'บรรทัดที่ ' . ((int)$index + 1) . ' ต้องมีรายละเอียด');
            }
            if (mb_strlen($description) > 255) {
                throw new ProjectColumnException(422, 'รายละเอียดยาวได้ไม่เกิน 255 ตัวอักษร');
            }
            $quantity = ProjectCampaign::checkedMoney($raw['quantity'] ?? null, 'จำนวน');
            if ((float)$quantity <= 0) {
                throw new ProjectColumnException(422, 'จำนวนต้องมากกว่า 0');
            }
            $unitPrice = ProjectCampaign::checkedMoney($raw['unit_price'] ?? null, 'ราคาต่อหน่วย');
            $discount = ProjectCampaign::checkedMoney($raw['line_discount'] ?? null, 'ส่วนลด');
            $items[] = [
                'description' => $description,
                'quantity' => $quantity,
                'unit_price' => $unitPrice,
                'line_discount' => $discount,
                'line_total' => self::lineTotal($quantity, $unitPrice, $discount),
            ];
        }
        return $items;
    }

    /**
     * ตรวจหมายเหตุ: ยาวไม่เกิน 255 ค่าว่างเป็น NULL
     *
     * @param mixed $raw ค่าที่ client ส่งมา
     * @return string|null หมายเหตุ
     * @throws ProjectColumnException 422 เมื่อยาวเกิน
     */
    private static function checkedNote(mixed $raw): ?string
    {
        if ($raw === null) return null;
        if (!is_string($raw)) {
            throw new ProjectColumnException(422, 'หมายเหตุไม่ถูกต้อง');
        }
        $note = trim($raw);
        if (mb_strlen($note) > 255) {
            throw new ProjectColumnException(422, 'หมายเหตุยาวได้ไม่เกิน 255 ตัวอักษร');
        }
        return $note === '' ? null : $note;
    }

    /* ── สร้าง/แก้ร่าง ── */

    /**
     * สร้างเอกสารร่าง (สมาชิกขึ้นไป) ร่างยังไม่มีเลข (REQ-F7)
     *
     * @param int $projectId รหัสโปรเจกต์
     * @param int $userId ผู้สร้าง
     * @param array<string, mixed> $input doc_type, contact_id?, issue_date?, due_date?, vat_mode?, withholding_rate?, note?, items[]
     * @return int รหัสเอกสาร
     * @throws ProjectColumnException 422/404
     */
    public static function createDraft(int $projectId, int $userId, array $input): int
    {
        $type = self::checkedType($input['doc_type'] ?? null);
        $items = self::checkedItems($input['items'] ?? null);
        $contactId = self::checkedContact($projectId, $input['contact_id'] ?? null);

        DB::run(
            'INSERT INTO project_documents (project_id, doc_type, contact_id, issue_date, due_date, vat_mode, withholding_rate, note, created_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $projectId,
                $type,
                $contactId,
                self::checkedDate($input['issue_date'] ?? null, 'วันที่เอกสาร'),
                self::checkedDate($input['due_date'] ?? null, 'วันครบกำหนด'),
                self::checkedVatMode($input['vat_mode'] ?? 'excluded'),
                self::checkedWithholdingRate($input['withholding_rate'] ?? '0'),
                self::checkedNote($input['note'] ?? null),
                $userId > 0 ? $userId : null,
            ]
        );
        $id = (int)DB::conn()->lastInsertId();
        self::writeItems($id, $items);
        return $id;
    }

    /**
     * แก้เอกสารร่าง: เขียนทุกช่องที่ส่งมา รายการส่งมาเมื่อไหร่แทนทั้งชุด
     * เอกสารที่ออกแล้วแก้ได้เฉพาะหมายเหตุ/วันครบกำหนด (EDGE-F2)
     *
     * @param int $projectId รหัสโปรเจกต์
     * @param int $id รหัสเอกสาร
     * @param array<string, mixed> $input คีย์ที่ส่งมา
     * @throws ProjectColumnException 404/422
     */
    public static function updateDraft(int $projectId, int $id, array $input): void
    {
        $document = self::find($projectId, $id);
        if (!$document) {
            throw new ProjectColumnException(404, 'ไม่พบเอกสาร');
        }
        $state = (string)$document['state'];
        if ($state === 'cancelled') {
            throw new ProjectColumnException(422, 'เอกสารที่ยกเลิกแก้ไม่ได้');
        }

        $has = static fn(string $key): bool => array_key_exists($key, $input);

        if ($state === 'draft') {
            $sets = [];
            $params = [];
            if ($has('contact_id')) {
                $sets[] = 'contact_id = ?';
                $params[] = self::checkedContact($projectId, $input['contact_id']);
            }
            if ($has('issue_date')) {
                $sets[] = 'issue_date = ?';
                $params[] = self::checkedDate($input['issue_date'], 'วันที่เอกสาร');
            }
            if ($has('due_date')) {
                $sets[] = 'due_date = ?';
                $params[] = self::checkedDate($input['due_date'], 'วันครบกำหนด');
            }
            if ($has('vat_mode')) {
                $sets[] = 'vat_mode = ?';
                $params[] = self::checkedVatMode($input['vat_mode']);
            }
            if ($has('withholding_rate')) {
                $sets[] = 'withholding_rate = ?';
                $params[] = self::checkedWithholdingRate($input['withholding_rate']);
            }
            if ($has('note')) {
                $sets[] = 'note = ?';
                $params[] = self::checkedNote($input['note']);
            }
            if ($sets !== []) {
                $params[] = $id;
                DB::run('UPDATE project_documents SET ' . implode(', ', $sets) . ' WHERE id = ?', $params);
            }
            if ($has('items')) {
                self::writeItems($id, self::checkedItems($input['items']));
            }
            return;
        }

        // เอกสารที่ออกแล้ว (issued/sent): แก้ได้เฉพาะหมายเหตุและวันครบกำหนด (EDGE-F2)
        // ช่องอื่นที่ส่งมาตอบ 422 ทันที ไม่เงียบผ่าน (กัน client เข้าใจว่าบันทึกแล้ว)
        $frozen = ['contact_id', 'issue_date', 'vat_mode', 'withholding_rate', 'items'];
        foreach ($frozen as $key) {
            if ($has($key)) {
                throw new ProjectColumnException(422, 'เอกสารที่ออกแล้วแก้ได้เฉพาะหมายเหตุและวันครบกำหนด ตัวเลขเงินแก้ไม่ได้');
            }
        }
        $sets = [];
        $params = [];
        if ($has('note')) {
            $sets[] = 'note = ?';
            $params[] = self::checkedNote($input['note']);
        }
        if ($has('due_date')) {
            $sets[] = 'due_date = ?';
            $params[] = self::checkedDate($input['due_date'], 'วันครบกำหนด');
        }
        if ($sets === []) {
            throw new ProjectColumnException(422, 'เอกสารที่ออกแล้วแก้ได้เฉพาะหมายเหตุและวันครบกำหนด ตัวเลขเงินแก้ไม่ได้');
        }
        $params[] = $id;
        DB::run('UPDATE project_documents SET ' . implode(', ', $sets) . ' WHERE id = ?', $params);
    }

    /**
     * ผู้ซื้อ/ผู้ขายที่เลือกต้องเป็นรายชื่อของโปรเจกต์เดียวกัน
     *
     * @param int $projectId รหัสโปรเจกต์
     * @param mixed $raw รหัสรายชื่อ (ค่าว่าง = ไม่เลือก)
     * @return int|null รหัสรายชื่อหรือ NULL
     * @throws ProjectColumnException 404 เมื่อไม่พบ
     */
    private static function checkedContact(int $projectId, mixed $raw): ?int
    {
        if ($raw === null || $raw === '') return null;
        $exists = DB::run(
            'SELECT id FROM project_contacts WHERE id = ? AND project_id = ?',
            [(int)$raw, $projectId]
        )->fetchColumn();
        if (!$exists) {
            throw new ProjectColumnException(404, 'ไม่พบรายชื่อในสมุดรายชื่อ');
        }
        return (int)$raw;
    }

    /**
     * เขียนรายการสินค้า/บริการทั้งชุด (แทนของเดิม)
     *
     * @param int $documentId รหัสเอกสาร
     * @param list<array{description: string, quantity: string, unit_price: string, line_discount: string, line_total: string}> $items รายการที่ตรวจแล้ว
     */
    private static function writeItems(int $documentId, array $items): void
    {
        DB::run('DELETE FROM project_document_items WHERE document_id = ?', [$documentId]);
        $values = [];
        $params = [];
        foreach ($items as $sort => $item) {
            $values[] = '(?, ?, ?, ?, ?, ?, ?)';
            array_push(
                $params,
                $documentId,
                $item['description'],
                $item['quantity'],
                $item['unit_price'],
                $item['line_discount'],
                $item['line_total'],
                $sort
            );
        }
        DB::run(
            'INSERT INTO project_document_items (document_id, description, quantity, unit_price, line_discount, line_total, sort)
             VALUES ' . implode(', ', $values),
            $params
        );
    }

    /* ── ออกเอกสาร / ส่ง / ยกเลิก / แปลง ── */

    /**
     * ออกเอกสาร (REQ-F7): คำนวณยอดค้างไว้ (freeze) และออกเลขรันต่อโปรเจกต์-ชนิด-
     * ปีพ.ศ. ของวันที่ออก (EDGE-F4) ใน lock ของโปรเจกต์ สองคนกดพร้อมกันได้เลขต่อกัน
     * (EDGE-F1) เอกสารต้องมีรายการอย่างน้อยหนึ่งบรรทัด
     *
     * @param int $projectId รหัสโปรเจกต์
     * @param int $id รหัสเอกสาร
     * @param int $userId ผู้ออก
     * @param array<string, mixed> $input issue_date? (ค่าว่างใช้วันนี้ของเซิร์ฟเวอร์)
     * @return array{doc_number: string, issue_date: string}
     * @throws ProjectColumnException 404/422
     */
    public static function issue(int $projectId, int $id, int $userId, array $input): array
    {
        $issueDate = self::checkedDate($input['issue_date'] ?? null, 'วันที่ออกเอกสาร')
            ?? date('Y-m-d');

        /** @var array{doc_number: string, issue_date: string} $result */
        $result = ProjectColumn::locked($projectId, static function () use ($projectId, $id, $userId, $issueDate): array {
            $document = self::find($projectId, $id);
            if (!$document) {
                throw new ProjectColumnException(404, 'ไม่พบเอกสาร');
            }
            if ((string)$document['state'] !== 'draft') {
                throw new ProjectColumnException(422, 'เอกสารนี้ออกไปแล้ว');
            }
            $itemCount = (int)DB::run(
                'SELECT COUNT(*) FROM project_document_items WHERE document_id = ?',
                [$id]
            )->fetchColumn();
            if ($itemCount === 0) {
                throw new ProjectColumnException(422, 'เอกสารต้องมีรายการสินค้า/บริการก่อนออกเอกสาร');
            }

            // เลขรันต่อโปรเจกต์-ชนิด-ปีพ.ศ. ของวันที่ออก (EDGE-F4) — ใน lock จึงไม่ซ้ำ
            $year = (int)(new DateTime($issueDate))->format('Y') + 543;
            $seq = (int)DB::run(
                'SELECT COALESCE(MAX(doc_seq), 0) + 1 FROM project_documents
                 WHERE project_id = ? AND doc_type = ? AND doc_year = ?',
                [$projectId, $document['doc_type'], $year]
            )->fetchColumn();
            $number = self::TYPE_PREFIX[(string)$document['doc_type']] . '-' . $year . '-' . str_pad((string)$seq, 4, '0', STR_PAD_LEFT);

            $items = self::checkedItems(DB::run(
                'SELECT description, quantity, unit_price, line_discount, line_total FROM project_document_items
                 WHERE document_id = ? ORDER BY sort, id',
                [$id]
            )->fetchAll());
            $totals = self::computeTotals($items, (string)$document['vat_mode'], (string)$document['withholding_rate']);

            DB::run(
                'UPDATE project_documents
                 SET doc_year = ?, doc_seq = ?, doc_number = ?, state = "issued", issue_date = ?,
                     subtotal = ?, vat = ?, withholding = ?, net_total = ?,
                     issued_by = ?, issued_at = CURRENT_TIMESTAMP
                 WHERE id = ?',
                [
                    $year, $seq, $number, $issueDate,
                    $totals['subtotal'], $totals['vat'], $totals['withholding'], $totals['net_total'],
                    $userId > 0 ? $userId : null, $id,
                ]
            );
            return ['doc_number' => $number, 'issue_date' => $issueDate];
        });
        return $result;
    }

    /**
     * ทำเครื่องหมายว่าส่งเอกสารให้ลูกค้าแล้ว (REQ-F9) issued → sent
     *
     * @param int $projectId รหัสโปรเจกต์
     * @param int $id รหัสเอกสาร
     * @throws ProjectColumnException 404/422
     */
    public static function markSent(int $projectId, int $id): void
    {
        ProjectColumn::locked($projectId, static function () use ($projectId, $id): void {
            $document = self::find($projectId, $id);
            if (!$document) {
                throw new ProjectColumnException(404, 'ไม่พบเอกสาร');
            }
            if ((string)$document['state'] !== 'issued') {
                throw new ProjectColumnException(422, 'ทำเครื่องหมายส่งได้เฉพาะเอกสารที่ออกแล้ว');
            }
            DB::run('UPDATE project_documents SET state = "sent" WHERE id = ?', [$id]);
        });
    }

    /**
     * ยกเลิกเอกสาร (REQ-F7): เอกสารที่ออกแล้วลบไม่ได้ เลขยังอยู่หลังยกเลิก
     *
     * @param int $projectId รหัสโปรเจกต์
     * @param int $id รหัสเอกสาร
     * @param int $userId ผู้ยกเลิก
     * @throws ProjectColumnException 404/422
     */
    public static function cancel(int $projectId, int $id, int $userId): void
    {
        ProjectColumn::locked($projectId, static function () use ($projectId, $id, $userId): void {
            $document = self::find($projectId, $id);
            if (!$document) {
                throw new ProjectColumnException(404, 'ไม่พบเอกสาร');
            }
            if ((string)$document['state'] === 'draft') {
                throw new ProjectColumnException(422, 'ร่างลบทิ้งได้เลย ไม่ต้องยกเลิก');
            }
            if ((string)$document['state'] === 'cancelled') {
                throw new ProjectColumnException(422, 'เอกสารนี้ยกเลิกไปแล้ว');
            }
            DB::run(
                'UPDATE project_documents SET state = "cancelled", cancelled_by = ?, cancelled_at = CURRENT_TIMESTAMP WHERE id = ?',
                [$userId > 0 ? $userId : null, $id]
            );
        });
    }

    /**
     * ลบร่าง (REQ-F7): เอกสารที่ออกแล้ว/ยกเลิกแล้วลบไม่ได้ เลขจึงไม่ถูกใช้ซ้ำ
     *
     * @param int $projectId รหัสโปรเจกต์
     * @param int $id รหัสเอกสาร
     * @throws ProjectColumnException 404/422
     */
    public static function deleteDraft(int $projectId, int $id): void
    {
        ProjectColumn::locked($projectId, static function () use ($projectId, $id): void {
            $document = self::find($projectId, $id);
            if (!$document) {
                throw new ProjectColumnException(404, 'ไม่พบเอกสาร');
            }
            if ((string)$document['state'] !== 'draft') {
                throw new ProjectColumnException(422, 'เอกสารที่ออกแล้วลบไม่ได้ ทำได้แค่ยกเลิก และเลขยังอยู่');
            }
            DB::run('DELETE FROM project_documents WHERE id = ?', [$id]);
        });
    }

    /**
     * แปลงใบเสนอราคาเป็นใบแจ้งหนี้ (REQ-F8): ได้ใบแจ้งหนี้ร่างที่คัดลอกรายการ
     * ผู้ซื้อ/ผู้ขาย VAT หัก ณ ที่จ่าย และหมายเหตุมาครบ พร้อมผูกอ้างอิงใบเสนอราคา
     *
     * @param int $projectId รหัสโปรเจกต์
     * @param int $id รหัสใบเสนอราคา
     * @param int $userId ผู้แปลง
     * @return int รหัสใบแจ้งหนี้ร่างใหม่
     * @throws ProjectColumnException 404/422
     */
    public static function convertToInvoice(int $projectId, int $id, int $userId): int
    {
        /** @var int $newId */
        $newId = ProjectColumn::locked($projectId, static function () use ($projectId, $id, $userId): int {
            $document = self::find($projectId, $id);
            if (!$document) {
                throw new ProjectColumnException(404, 'ไม่พบเอกสาร');
            }
            if ((string)$document['doc_type'] !== 'quotation') {
                throw new ProjectColumnException(422, 'แปลงได้เฉพาะใบเสนอราคา');
            }
            if (!in_array((string)$document['state'], ['issued', 'sent'], true)) {
                throw new ProjectColumnException(422, 'แปลงได้เฉพาะใบเสนอราคาที่ออกเอกสารแล้ว');
            }
            DB::run(
                'INSERT INTO project_documents (project_id, doc_type, contact_id, issue_date, vat_mode, withholding_rate, note, quotation_id, created_by)
                 VALUES (?, "invoice", ?, ?, ?, ?, ?, ?, ?)',
                [
                    $projectId,
                    $document['contact_id'],
                    $document['issue_date'],
                    $document['vat_mode'],
                    $document['withholding_rate'],
                    $document['note'],
                    $id,
                    $userId > 0 ? $userId : null,
                ]
            );
            $newId = (int)DB::conn()->lastInsertId();
            $items = DB::run(
                'SELECT description, quantity, unit_price, line_discount, line_total FROM project_document_items
                 WHERE document_id = ? ORDER BY sort, id',
                [$id]
            )->fetchAll();
            self::writeItems($newId, self::checkedItems($items));
            return $newId;
        });
        return $newId;
    }

    /* ── การรับเงิน (REQ-F9, F11, EDGE-F3) ── */

    /**
     * บันทึกรับเงิน (ผู้ดูแลขึ้นไป) รับเงินได้เฉพาะใบแจ้งหนี้ที่ออกเอกสารแล้ว
     * (REQ-F9) ยอดเกินค้างไม่รับ (EDGE-F3) ยอดต้องมากกว่าศูนย์
     * ติ๊ก "ลงรายรับรายจ่ายของฉันด้วย" สร้างรายรับส่วนตัวของผู้กด (REQ-F11)
     *
     * @param int $projectId รหัสโปรเจกต์
     * @param int $id รหัสเอกสาร
     * @param int $userId ผู้รับเงิน
     * @param mixed $rawAmount จำนวนเงินที่รับ
     * @param bool $personalEntry ลงรายรับส่วนตัวด้วยหรือไม่
     * @return array{paid_amount: string, outstanding: string, finance_entry_id: int|null}
     * @throws ProjectColumnException 404/422
     */
    public static function addPayment(int $projectId, int $id, int $userId, mixed $rawAmount, bool $personalEntry): array
    {
        $amount = ProjectCampaign::checkedMoney($rawAmount, 'จำนวนเงินที่รับ');
        if ((float)$amount <= 0) {
            throw new ProjectColumnException(422, 'จำนวนเงินที่รับต้องมากกว่าศูนย์');
        }

        /** @var array{paid_amount: string, outstanding: string, finance_entry_id: int|null} $result */
        $result = ProjectColumn::locked($projectId, static function () use ($projectId, $id, $userId, $amount, $personalEntry): array {
            $document = self::find($projectId, $id);
            if (!$document) {
                throw new ProjectColumnException(404, 'ไม่พบเอกสาร');
            }
            // การรับเงินเป็นสถานะของใบแจ้งหนี้เท่านั้น (REQ-F9) ใบเสนอราคารับเงินไม่ได้
            if ((string)$document['doc_type'] !== 'invoice' || !in_array((string)$document['state'], ['issued', 'sent'], true)) {
                throw new ProjectColumnException(422, 'รับเงินได้เฉพาะใบแจ้งหนี้ที่ออกเอกสารแล้ว');
            }
            $net = (float)($document['net_total'] ?? 0);
            $paid = (float)DB::run(
                'SELECT COALESCE(SUM(amount), 0) FROM project_document_payments WHERE document_id = ?',
                [$id]
            )->fetchColumn();
            $outstanding = round($net - $paid, 2, PHP_ROUND_HALF_UP);
            if ($outstanding <= 0) {
                throw new ProjectColumnException(422, 'ใบแจ้งหนี้นี้ชำระครบแล้ว');
            }
            if ((float)$amount > $outstanding) {
                throw new ProjectColumnException(422, 'ยอดที่รับเกินยอดค้างชำระ (ค้าง ' . number_format($outstanding, 2) . ' บาท)');
            }

            $financeEntryId = null;
            if ($personalEntry && $userId > 0) {
                $financeEntryId = Finance::create($userId, [
                    'type' => 'income',
                    'amount' => $amount,
                    'category_id' => null,
                    'description' => 'รับเงิน ' . ($document['doc_number'] ?? 'ใบแจ้งหนี้') . ' · ' . (string)$document['doc_type'],
                    'txn_date' => date('Y-m-d'),
                ]);
            }

            DB::run(
                'INSERT INTO project_document_payments (document_id, amount, finance_entry_id, received_by) VALUES (?, ?, ?, ?)',
                [$id, $amount, $financeEntryId, $userId > 0 ? $userId : null]
            );
            $paidAfter = round($paid + (float)$amount, 2, PHP_ROUND_HALF_UP);
            return [
                'paid_amount' => (string)number_format($paidAfter, 2, '.', ''),
                'outstanding' => (string)number_format(max(round($net - $paidAfter, 2, PHP_ROUND_HALF_UP), 0), 2, '.', ''),
                'finance_entry_id' => $financeEntryId,
            ];
        });
        return $result;
    }

    /**
     * ลบการรับเงินหนึ่งครั้ง (ผู้ดูแลขึ้นไป) รายการรายรับส่วนตัวที่เคยส่งไปถูกลบตาม
     * (REQ-F11)
     *
     * @param int $projectId รหัสโปรเจกต์
     * @param int $id รหัสเอกสาร
     * @param int $paymentId รหัสการรับเงิน
     * @throws ProjectColumnException 404
     */
    public static function deletePayment(int $projectId, int $id, int $paymentId): void
    {
        ProjectColumn::locked($projectId, static function () use ($projectId, $id, $paymentId): void {
            $document = self::find($projectId, $id);
            if (!$document) {
                throw new ProjectColumnException(404, 'ไม่พบเอกสาร');
            }
            $payment = DB::run(
                'SELECT id, finance_entry_id FROM project_document_payments WHERE id = ? AND document_id = ?',
                [$paymentId, $id]
            )->fetch();
            if (!$payment) {
                throw new ProjectColumnException(404, 'ไม่พบการรับเงิน');
            }
            DB::run('DELETE FROM project_document_payments WHERE id = ?', [$paymentId]);
            if ($payment['finance_entry_id'] !== null) {
                // รายการรายรับส่วนตัวของคนที่กด ลบตามการรับเงินที่ถูกยกเลิก (REQ-F11)
                DB::run('DELETE FROM finances WHERE id = ?', [(int)$payment['finance_entry_id']]);
            }
        });
    }
}
