<?php
// =====================================================
// models/Subscription.php
// =====================================================

// cron.php และ test ที่เรียกโมเดลตรง ๆ ไม่มี autoloader จึงโหลดที่พึ่งพาเอง
require_once ROOT . '/core/ReminderDays.php';

class Subscription
{
    /**
     * รายการรายจ่ายประจำทั้งหมดของผู้ใช้ พร้อมวันแจ้งเตือนล่วงหน้า
     *
     * @param int $userId เจ้าของรายการ
     * @return array<int, array> แถวรายการ เรียงรายการที่ใช้งานก่อนแล้วตามวันครบกำหนด
     */
    public static function listForUser(int $userId): array
    {
        return DB::run(
            'SELECT id, name, amount, billing_cycle, next_due_date, alert_days, remind_days, is_active, notes
             FROM subscriptions
             WHERE user_id = ?
             ORDER BY is_active DESC, next_due_date ASC',
            [$userId]
        )->fetchAll();
    }

    public static function getById(int $id, int $userId): ?array
    {
        return DB::run(
            'SELECT * FROM subscriptions WHERE id = ? AND user_id = ?',
            [$id, $userId]
        )->fetch() ?: null;
    }

    /**
     * สร้างรายจ่ายประจำใหม่ และคืน id ที่เพิ่งสร้าง
     *
     * remind_days ถูก normalize เป็น CSV ก่อนบันทึก ส่วน alert_days เก็บค่ามากที่สุด
     * ของ remind_days ไว้ให้ไฮไลต์ "ใกล้ครบกำหนด" เดิมอ่าน (0 เมื่อไม่ติ๊กเลย)
     *
     * @param int   $userId เจ้าของรายการ
     * @param array $data   ข้อมูลรายการ (name, amount, billing_cycle, next_due_date, remind_days ฯลฯ)
     * @return int id ของรายการใหม่
     */
    public static function create(int $userId, array $data): int
    {
        $remindDays = ReminderDays::normalize($data['remind_days'] ?? '');
        $leads      = ReminderDays::parse($remindDays);
        $alertDays  = $leads === [] ? 0 : max($leads);

        DB::run(
            'INSERT INTO subscriptions (user_id, name, amount, billing_cycle, next_due_date, alert_days, remind_days, is_active, notes)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $userId,
                $data['name'],
                (float)($data['amount'] ?? 0),
                $data['billing_cycle'] ?? 'monthly',
                $data['next_due_date'],
                $alertDays,
                $remindDays,
                1,
                $data['notes'] ?? null,
            ]
        );
        return (int)DB::conn()->lastInsertId();
    }

    /**
     * แก้ไขรายจ่ายประจำของผู้ใช้ และคืนว่าแถวถูกพบหรือไม่
     *
     * remind_days ถูก normalize เป็น CSV ก่อนบันทึก ส่วน alert_days เก็บค่ามากที่สุด
     * ของ remind_days ไว้ให้ไฮไลต์ "ใกล้ครบกำหนด" เดิมอ่าน (0 เมื่อไม่ติ๊กเลย)
     *
     * @param int   $id     รหัสรายการ
     * @param int   $userId เจ้าของรายการ
     * @param array $data   ข้อมูลชุดใหม่
     * @return bool true เมื่อพบแถวและบันทึกแล้ว
     */
    public static function update(int $id, int $userId, array $data): bool
    {
        $remindDays = ReminderDays::normalize($data['remind_days'] ?? '');
        $leads      = ReminderDays::parse($remindDays);
        $alertDays  = $leads === [] ? 0 : max($leads);

        return DB::run(
            'UPDATE subscriptions
             SET name=?, amount=?, billing_cycle=?, next_due_date=?, alert_days=?, remind_days=?, is_active=?, notes=?
             WHERE id = ? AND user_id = ?',
            [
                $data['name'],
                (float)$data['amount'],
                $data['billing_cycle'],
                $data['next_due_date'],
                $alertDays,
                $remindDays,
                (int)$data['is_active'],
                $data['notes'] ?? null,
                $id,
                $userId,
            ]
        )->rowCount() > 0;
    }

    public static function delete(int $id, int $userId): bool
    {
        return DB::run(
            'DELETE FROM subscriptions WHERE id = ? AND user_id = ?',
            [$id, $userId]
        )->rowCount() > 0;
    }

    /**
     * Advance next_due_date by one billing cycle
     *
     * remind_days ไม่ถูกแตะ รอบถัดไปจึงยังแจ้งตามวันที่ผู้ใช้ติ๊กไว้
     */
    public static function renew(int $id, int $userId): bool
    {
        $sub = self::getById($id, $userId);
        if (!$sub) return false;

        // Recurrence keeps a bill due on the 31st inside the next month
        // (28 Feb) where strtotime('+1 month') would spill into March.
        $newDate = $sub['billing_cycle'] === 'one_time'
            ? null // one-time can't be renewed
            : Recurrence::next($sub['next_due_date'], $sub['billing_cycle']);
        if ($newDate === null) return false;

        DB::run(
            'UPDATE subscriptions SET next_due_date = ? WHERE id = ? AND user_id = ?',
            [$newDate, $id, $userId]
        );
        return true;
    }

    /**
     * รายการแจ้งเตือนบิลที่ถึงกำหนดในวันนี้
     *
     * ดึงรายการที่ยังใช้งานและมีวันแจ้งเตือนด้วยคำสั่งเดียว แล้วเทียบ
     * next_due_date ลบวันล่วงหน้าแต่ละค่ากับ $today สำหรับทุก lead L
     * ใน remind_days ที่ next_due_date − L วัน = $today
     *
     * @param int    $userId เจ้าของรายการ
     * @param string $today  วันที่ของวันนี้ (Y-m-d) ตามเขตเวลาของผู้ใช้
     * @return array<int, array{subscription: array, date: string, lead_days: int}>
     *         เรียงตามวันครบกำหนดแล้วตามชื่อ
     */
    public static function dueReminders(int $userId, string $today): array
    {
        $rows = DB::run(
            "SELECT id, name, amount, billing_cycle, next_due_date, alert_days, remind_days, is_active, notes
             FROM subscriptions
             WHERE user_id = ? AND is_active = 1 AND remind_days <> ''",
            [$userId]
        )->fetchAll();

        $items = [];
        foreach ($rows as $sub) {
            foreach (ReminderDays::parse((string)$sub['remind_days']) as $lead) {
                // วันของรายการลบจำนวนวันล่วงหน้าต้องตรงกับวันนี้
                $reminderDate = (new DateTimeImmutable((string)$sub['next_due_date']))
                    ->modify('-' . $lead . ' days')
                    ->format('Y-m-d');
                if ($reminderDate !== $today) continue;

                $items[] = [
                    'subscription' => $sub,
                    'date'         => (string)$sub['next_due_date'],
                    'lead_days'    => $lead,
                ];
            }
        }

        usort($items, static function (array $a, array $b): int {
            $byDate = strcmp((string)$a['date'], (string)$b['date']);
            return $byDate !== 0
                ? $byDate
                : strcmp((string)$a['subscription']['name'], (string)$b['subscription']['name']);
        });
        return $items;
    }
}
