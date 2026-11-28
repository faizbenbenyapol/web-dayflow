<?php
// =====================================================
// models/ProjectCampaign.php — แคมเปญของโปรเจกต์การตลาด
//
// แคมเปญเก็บงบ เงินที่ใช้จริง ช่วงวัน เป้าหมาย และผลลัพธ์ที่กรอกเอง 4 ช่อง
// (ยอดเห็น คลิก ลูกค้าเป้าหมาย ยอดขาย) เงินทุกค่าเป็น DECIMAL(12,2) ปัดครึ่งขึ้น
// (half-up) ที่ระดับค่าเดียว ตามกฎหัวข้อ 6 ของสเปก การจัดการต้องเป็นผู้ดูแลขึ้นไป
// (ตารางสิทธิ์: ตั้งค่าโปรเจกต์ งบ) ส่วนผลลัพธ์ที่กรอกเองก็ถือเป็นการตั้งค่าแคมเปญ
// =====================================================

// ProjectColumnException อยู่ใน ProjectColumn.php autoloader หาจากชื่อคลาสไม่เจอ จึงต้องโหลดเอง
require_once __DIR__ . '/ProjectColumn.php';

class ProjectCampaign
{
    /** ความยาวชื่อแคมเปญสูงสุด (ตรงกับ VARCHAR(120)) */
    public const MAX_NAME = 120;

    /** ผลลัพธ์ที่กรอกเองได้ ใช้เป็นตัวหารของต้นทุนต่อผลได้ทุกช่อง */
    public const METRICS = ['seen', 'clicks', 'leads', 'sales'];

    /** ชื่อภาษาไทยของผลลัพธ์ ใช้ในบรรทัดประวัติและข้อผิดพลาด */
    public const METRIC_LABELS = ['seen' => 'ยอดเห็น', 'clicks' => 'คลิก', 'leads' => 'ลูกค้าเป้าหมาย', 'sales' => 'ยอดขาย'];

    /** เงินมากสุดที่ DECIMAL(12,2) เก็บได้ */
    private const MAX_MONEY = '9999999999.99';

    /**
     * แปลงค่าเงินจาก client: ตัวเลขหรือสตริงที่ถอดคอมมาได้ ปัดครึ่งขึ้น 2 ตำแหน่ง
     *
     * @param mixed $raw ค่าที่ client ส่งมา (null = ล้างค่า)
     * @param string $label ชื่อช่องในข้อความผิดพลาด
     * @return string|null ค่าเงินรูปแบบ "12345.67" หรือ null เมื่อไม่ระบุ
     * @throws ProjectColumnException 422 เมื่อค่าไม่ใช่ตัวเลข ติดลบ หรือเกินขอบเขต
     */
    public static function checkedMoney(mixed $raw, string $label): ?string
    {
        if ($raw === null) return null;
        if (is_int($raw) || is_float($raw)) {
            $raw = (string)$raw;
        }
        if (!is_string($raw)) {
            throw new ProjectColumnException(422, $label . 'ไม่ถูกต้อง');
        }
        $text = str_replace([',', "\xC2\xA0", ' '], ['', ' ', ''], trim($raw));
        if ($text === '') return null;
        if (!is_numeric($text)) {
            throw new ProjectColumnException(422, $label . 'ต้องเป็นตัวเลข');
        }
        $value = (float)$text;
        if ($value < 0) {
            throw new ProjectColumnException(422, $label . 'ต้องไม่ติดลบ');
        }
        // ปัดครึ่งขึ้นที่ 2 ตำแหน่ง (กฎเงินของสเปก) แล้วจำกัดขอบเขตของ DECIMAL(12,2)
        // เทียบตัวเลขด้วย float แทน bccomp เพราะเครื่องไม่มี bcmath ค่าที่ตรวจแล้วถูก
        // เก็บเป็นสตริงทศนิยม 2 ตำแหน่งเสมอ จึงไม่มีความคลาดจาก float รั่วเข้าฐานข้อมูล
        $rounded = (string)number_format(round($value, 2, PHP_ROUND_HALF_UP), 2, '.', '');
        if ((float)$rounded > (float)self::MAX_MONEY) {
            throw new ProjectColumnException(422, $label . 'มากเกินที่เก็บได้');
        }
        return $rounded;
    }

    /**
     * ตรวจตัวเลขผลลัพธ์ (ยอดเห็น คลิก ลูกค้าเป้าหมาย): จำนวนเต็มไม่ติดลบ
     *
     * @param mixed $raw ค่าที่ client ส่งมา
     * @param string $label ชื่อช่องในข้อความผิดพลาด
     * @return int จำนวนเต็ม
     * @throws ProjectColumnException 422 เมื่อค่าไม่ใช่จำนวนเต็มหรือติดลบ
     */
    private static function checkedCount(mixed $raw, string $label): int
    {
        if (is_int($raw)) {
            if ($raw < 0) {
                throw new ProjectColumnException(422, $label . 'ต้องไม่ติดลบ');
            }
            return $raw;
        }
        if (!is_string($raw) || !ctype_digit(trim($raw))) {
            throw new ProjectColumnException(422, $label . 'ต้องเป็นจำนวนเต็มไม่ติดลบ');
        }
        $digits = trim($raw);
        // ตัวเลขยาวเกินเก็บเป็น BIGINT ไม่รับ ไม่ clamp เงียบ ๆ (ผู้ตรวจอิสระ P2
        // เจอค่า 20 หลักถูกหุบเป็น PHP_INT_MAX)
        if (strlen($digits) > 18 || (int)$digits > 999999999999999999) {
            throw new ProjectColumnException(422, $label . 'มากเกินที่เก็บได้');
        }
        return (int)$digits;
    }

    /**
     * ตรวจวันที่: ค่าว่างคือไม่มีวัน ค่าอื่นต้องเป็น Y-m-d จริง
     *
     * @param mixed $raw ค่าที่ client ส่งมา
     * @param string $label ชื่อช่องในข้อความผิดพลาด
     * @return string|null วันที่รูปแบบ Y-m-d หรือ null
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
        $info = date_parse_from_format('Y-m-d', $date);
        if ($info['warning_count'] > 0 || $info['error_count'] > 0) {
            throw new ProjectColumnException(422, $label . 'ไม่ถูกต้อง');
        }
        return $date;
    }

    /**
     * แคมเปญทั้งหมดของโปรเจค พร้อมผลลัพธ์และจำนวนโพสต์ที่ผูก
     *
     * @param int $projectId รหัสโปรเจค
     * @return list<array<string, mixed>> แคมเปญเรียงตามที่สร้างล่าสุดก่อน
     */
    public static function listForProject(int $projectId): array
    {
        $rows = DB::run(
            'SELECT c.id, c.name, c.goal, c.start_date, c.end_date, c.budget, c.spent, c.metric,
                    r.seen, r.clicks, r.leads, r.sales,
                    (SELECT COUNT(*) FROM project_tasks t WHERE t.campaign_id = c.id) AS post_count
             FROM project_campaigns c
             LEFT JOIN project_campaign_results r ON r.campaign_id = c.id
             WHERE c.project_id = ?
             ORDER BY c.created_at DESC, c.id DESC',
            [$projectId]
        )->fetchAll();

        return array_map(static fn(array $row): array => [
            'id' => (int)$row['id'],
            'name' => (string)$row['name'],
            'goal' => $row['goal'] === null ? null : (string)$row['goal'],
            'start_date' => $row['start_date'] === null ? null : (string)$row['start_date'],
            'end_date' => $row['end_date'] === null ? null : (string)$row['end_date'],
            'budget' => $row['budget'] === null ? null : (string)$row['budget'],
            'spent' => $row['spent'] === null ? null : (string)$row['spent'],
            'metric' => $row['metric'] === null ? null : (string)$row['metric'],
            'seen' => $row['seen'] === null ? 0 : (int)$row['seen'],
            'clicks' => $row['clicks'] === null ? 0 : (int)$row['clicks'],
            'leads' => $row['leads'] === null ? 0 : (int)$row['leads'],
            'sales' => $row['sales'] === null ? '0.00' : (string)$row['sales'],
            'post_count' => (int)$row['post_count'],
        ], $rows);
    }

    /**
     * หาแคมเปญตามรหัส (ไม่ตรวจสิทธิ์ของโปรเจค ผู้เรียกตรวจเอง)
     *
     * @param int $id รหัสแคมเปญ
     * @return array<string, mixed>|null แถว หรือ null เมื่อไม่พบ
     */
    public static function find(int $id): ?array
    {
        return DB::run('SELECT * FROM project_campaigns WHERE id = ?', [$id])->fetch() ?: null;
    }

    /**
     * ตรวจข้อมูลแคมเปญทั้งก้อน: ชื่อ เป้าหมาย ช่วงวัน งบ ใช้จริง ผลลัพธ์
     *
     * @param array<string, mixed> $input ค่าดิบจาก client (คีย์ที่ไม่ส่งมาใช้ค่าเริ่มต้น)
     * @param bool $isCreate true = สร้างใหม่ (ทุกช่องใช้ค่าเริ่มต้น) false = แก้ (แตะเฉพาะคีย์ที่ส่งมา)
     * @return array<string, mixed> ค่าที่ตรวจแล้วพร้อมเขียน
     * @throws ProjectColumnException 422 เมื่อค่าใดผิดกฎ
     */
    private static function checkedInput(array $input, bool $isCreate): array
    {
        $get = static function (string $key) use ($input): mixed {
            return array_key_exists($key, $input) ? $input[$key] : null;
        };

        $data = [];
        if ($isCreate || array_key_exists('name', $input)) {
            $name = self::checkedName($get('name'));
            $data['name'] = $name;
        }
        if ($isCreate || array_key_exists('goal', $input)) {
            $goal = $get('goal');
            if ($goal === null || !is_string($goal) || trim(str_replace("\xC2\xA0", ' ', $goal)) === '') {
                $data['goal'] = null;
            } else {
                $goal = trim(str_replace("\xC2\xA0", ' ', $goal));
                if (mb_strlen($goal) > 255) {
                    throw new ProjectColumnException(422, 'เป้าหมายยาวได้ไม่เกิน 255 ตัวอักษร');
                }
                $data['goal'] = $goal;
            }
        }
        if ($isCreate || array_key_exists('start_date', $input)) {
            $data['start_date'] = self::checkedDate($get('start_date'), 'วันเริ่มแคมเปญ');
        }
        if ($isCreate || array_key_exists('end_date', $input)) {
            $data['end_date'] = self::checkedDate($get('end_date'), 'วันจบแคมเปญ');
        }
        if ($isCreate || array_key_exists('budget', $input)) {
            $data['budget'] = self::checkedMoney($get('budget'), 'งบประมาณ');
        }
        if ($isCreate || array_key_exists('spent', $input)) {
            $data['spent'] = self::checkedMoney($get('spent'), 'เงินที่ใช้จริง');
        }
        if ($isCreate || array_key_exists('metric', $input)) {
            $metric = $get('metric');
            if ($metric === null || $metric === '' ) {
                $data['metric'] = null;
            } elseif (is_string($metric) && in_array($metric, self::METRICS, true)) {
                $data['metric'] = $metric;
            } else {
                throw new ProjectColumnException(422, 'ผลลัพธ์ที่เลือกไม่ถูกต้อง');
            }
        }
        // ผลลัพธ์กรอกทีหลังได้: ส่งมาเมื่อไหร่ตรวจทั้งชุด (สร้างใหม่โดยไม่ส่ง = เริ่มที่ 0)
        if (array_key_exists('results', $input)) {
            $results = $get('results');
            if (!is_array($results)) {
                throw new ProjectColumnException(422, 'ข้อมูลผลลัพธ์ไม่ถูกต้อง');
            }
            $data['results'] = [
                'seen' => self::checkedCount($results['seen'] ?? 0, 'ยอดเห็น'),
                'clicks' => self::checkedCount($results['clicks'] ?? 0, 'คลิก'),
                'leads' => self::checkedCount($results['leads'] ?? 0, 'ลูกค้าเป้าหมาย'),
                'sales' => self::checkedMoney($results['sales'] ?? null, 'ยอดขาย') ?? '0.00',
            ];
        }
        return $data;
    }

    /**
     * ชื่อแคมเปญที่ทำความสะอาดแล้ว ใช้ร่วมกับ checkedInput
     *
     * @param mixed $raw ค่าที่ client ส่งมา
     * @return string ชื่อที่ตรวจแล้ว
     * @throws ProjectColumnException 422 เมื่อค่าว่างหรือยาวเกิน
     */
    private static function checkedName(mixed $raw): string
    {
        if (!is_string($raw)) {
            throw new ProjectColumnException(422, 'ชื่อแคมเปญไม่ถูกต้อง');
        }
        $name = trim(str_replace("\xC2\xA0", ' ', $raw));
        if ($name === '') {
            throw new ProjectColumnException(422, 'กรุณาระบุชื่อแคมเปญ');
        }
        if (mb_strlen($name) > self::MAX_NAME) {
            throw new ProjectColumnException(422, 'ชื่อแคมเปญยาวได้ไม่เกิน ' . self::MAX_NAME . ' ตัวอักษร');
        }
        return $name;
    }

    /**
     * สร้างแคมเปญใหม่ (ผู้ดูแลขึ้นไป ตรวจสิทธิ์ที่ controller)
     *
     * @param int $projectId รหัสโปรเจค
     * @param array<string, mixed> $input ค่าดิบจาก client
     * @return int รหัสแคมเปญใหม่
     * @throws ProjectColumnException 422 เมื่อค่าใดผิดกฎ
     */
    public static function create(int $projectId, array $input): int
    {
        $data = self::checkedInput($input, true);
        // ผลลัพธ์ส่งมาเมื่อไหร่เขียนเมื่อนั้น ไม่ส่งมาเริ่มที่ 0 และเติมทีหลังได้
        $results = $data['results'] ?? null;
        unset($data['results']);

        $columns = ['project_id'];
        $placeholders = ['?'];
        $params = [$projectId];
        foreach ($data as $key => $value) {
            $columns[] = "`$key`";
            $placeholders[] = '?';
            $params[] = $value;
        }
        DB::run(
            'INSERT INTO project_campaigns (' . implode(', ', $columns) . ') VALUES (' . implode(', ', $placeholders) . ')',
            $params
        );
        $id = (int)DB::conn()->lastInsertId();
        if ($results !== null) {
            self::writeResults($id, $results);
        }
        return $id;
    }

    /**
     * แก้แคมเปญ เขียนเฉพาะคีย์ที่ client ส่งมา และ upsert ผลลัพธ์ถ้าส่งมาด้วย
     *
     * @param int $projectId รหัสโปรเจค
     * @param int $id รหัสแคมเปญ
     * @param array<string, mixed> $input ค่าดิบจาก client
     * @return bool มีการเปลี่ยนแปลงหรือไม่
     * @throws ProjectColumnException 404 เมื่อไม่พบ / 422 เมื่อค่าใดผิดกฎ
     */
    public static function update(int $projectId, int $id, array $input): bool
    {
        $data = self::checkedInput($input, false);
        $results = $data['results'] ?? null;
        unset($data['results']);

        return ProjectColumn::locked($projectId, static function () use ($projectId, $id, $data, $results): bool {
            $exists = DB::run(
                'SELECT id FROM project_campaigns WHERE id = ? AND project_id = ?',
                [$id, $projectId]
            )->fetchColumn();
            if ($exists === false) {
                throw new ProjectColumnException(404, 'ไม่พบแคมเปญ');
            }

            $changed = false;
            if ($data !== []) {
                $sets = [];
                $params = [];
                foreach ($data as $key => $value) {
                    $sets[] = "`$key` = ?";
                    $params[] = $value;
                }
                DB::run(
                    'UPDATE project_campaigns SET ' . implode(', ', $sets) . ' WHERE id = ? AND project_id = ?',
                    array_merge($params, [$id, $projectId])
                );
                $changed = true;
            }
            if ($results !== null) {
                self::writeResults((int)$id, $results);
                $changed = true;
            }
            return $changed;
        });
    }

    /**
     * เขียนผลลัพธ์ของแคมเปญหนึ่งแถว (แทนค่าทั้งชุด)
     *
     * @param int $campaignId รหัสแคมเปญ
     * @param array{seen: int, clicks: int, leads: int, sales: string} $results ค่าที่ตรวจแล้ว
     */
    private static function writeResults(int $campaignId, array $results): void
    {
        DB::run(
            'INSERT INTO project_campaign_results (campaign_id, seen, clicks, leads, sales) VALUES (?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE seen = VALUES(seen), clicks = VALUES(clicks), leads = VALUES(leads), sales = VALUES(sales)',
            [$campaignId, $results['seen'], $results['clicks'], $results['leads'], $results['sales']]
        );
    }

    /**
     * ลบแคมเปญ ผลลัพธ์หายตาม FK โพสต์ที่ผูกไว้ตั้งค่าแคมเปญเป็นว่าง (SET NULL)
     *
     * @param int $projectId รหัสโปรเจค
     * @param int $id รหัสแคมเปญ
     * @return string ชื่อที่ลบ (ใช้บันทึกประวัติ)
     * @throws ProjectColumnException 404 เมื่อไม่พบ
     */
    public static function delete(int $projectId, int $id): string
    {
        /** @var string $name */
        $name = ProjectColumn::locked($projectId, static function () use ($projectId, $id): string {
            $name = DB::run(
                'SELECT name FROM project_campaigns WHERE id = ? AND project_id = ?',
                [$id, $projectId]
            )->fetchColumn();
            if ($name === false) {
                throw new ProjectColumnException(404, 'ไม่พบแคมเปญ');
            }
            DB::run('DELETE FROM project_campaigns WHERE id = ? AND project_id = ?', [$id, $projectId]);
            return (string)$name;
        });
        return $name;
    }
}
