<?php
// =====================================================
// controllers/SubscriptionController.php
// =====================================================

require_once ROOT . '/models/Subscription.php';

class SubscriptionController
{
    private const BILLING_CYCLES = ['weekly', 'monthly', 'yearly', 'one_time'];
    // The `name` column is VARCHAR(150); anything longer is a 500 from strict mode.
    private const MAX_NAME       = 150;

    /**
     * หน้ารายจ่ายประจำ พร้อมค่าเริ่มวันแจ้งเตือนของรายการใหม่
     *
     * ส่งค่าเริ่มไปกับหน้าจอเพื่อให้ฟอร์มเพิ่มรายการติ๊กให้ก่อนโดยไม่ต้องยิง API เพิ่ม
     */
    public function index(): void
    {
        $pageTitle  = 'การแจ้งเตือน';
        $pageStyle  = 'subscriptions';
        $pageScript = 'subscriptions';
        $remindDefault = User::reminderDefaults(Auth::userId())['subscription'];

        require ROOT . '/views/layout/header.php';
        require ROOT . '/views/subscriptions/index.php';
        require ROOT . '/views/layout/footer.php';
    }

    public function apiList(): void
    {
        $userId = Auth::userId();
        Response::json(['subscriptions' => Subscription::listForUser($userId)]);
    }

    public function apiCreate(): void
    {
        $userId = Auth::userId();
        $data   = $this->validateData();
        if (isset($data['error'])) Response::json(['error' => $data['error']], 422);

        // สร้างเสร็จไม่ส่ง Telegram ทันที ให้ cron แจ้งตามวันล่วงหน้าที่ติ๊กเท่านั้น
        $id  = Subscription::create($userId, $data);
        $sub = Subscription::getById($id, $userId);

        Response::json(['ok' => true, 'subscription' => $sub], 201);
    }

    public function apiUpdate(string $id): void
    {
        $userId = Auth::userId();
        $subId  = (int)$id;
        $sub    = Subscription::getById($subId, $userId);
        if (!$sub) Response::json(['error' => 'ไม่พบรายการ'], 404);

        $data = $this->validateData();
        if (isset($data['error'])) Response::json(['error' => $data['error']], 422);

        Subscription::update($subId, $userId, $data);
        Response::json(['ok' => true]);
    }

    public function apiDelete(string $id): void
    {
        $userId = Auth::userId();
        if (!Subscription::delete((int)$id, $userId)) {
            Response::json(['error' => 'ไม่พบรายการ'], 404);
        }
        Response::json(['ok' => true]);
    }

    public function apiRenew(string $id): void
    {
        $userId = Auth::userId();

        // renew() returns false for two different reasons — the subscription
        // is not yours, or it is a one-off that has no next cycle — and the
        // caller deserves to be told which.
        if (!Subscription::getById((int)$id, $userId)) {
            Response::json(['error' => 'ไม่พบรายการ'], 404);
        }
        if (!Subscription::renew((int)$id, $userId)) {
            Response::json(['error' => 'รายการนี้เป็นแบบครั้งเดียว ต่ออายุไม่ได้'], 400);
        }
        Response::json(['ok' => true]);
    }

    /**
     * ตรวจและประกอบข้อมูลรายจ่ายประจำจากคำขอ
     *
     * remind_days รับได้ทั้ง array และ CSV แล้ว normalize ให้เหลือเฉพาะ 0/1/3/7
     * เรียงและไม่ซ้ำ ส่วน alert_days ไม่รับจากผู้ใช้แล้วเพราะโมเดลคำนวณเอง
     * จากค่ามากที่สุดของ remind_days
     *
     * @return array ข้อมูลรายการ หรือ ['error' => ข้อความ] เมื่อไม่ผ่าน
     */
    private function validateData(): array
    {
        $name = Request::input('name', '');
        $date = Request::input('next_due_date', '');
        if (!$name) return ['error' => 'กรุณากรอกชื่อรายการ'];
        if (!$date) return ['error' => 'กรุณากรอกวันที่ครบกำหนดถัดไป'];

        $name = trim($name);
        $dateObj = DateTime::createFromFormat('Y-m-d', (string)$date);
        $amount = (float)Request::input('amount', 0);
        $cycle = Request::input('billing_cycle', 'monthly');
        // ฟอร์มส่งมาเป็น array ส่วนผู้เรียกอื่นอาจส่ง CSV มาได้ทั้งคู่
        $remindRaw  = Request::list('remind_days') ?? Request::input('remind_days', '');
        $remindDays = ReminderDays::normalize($remindRaw);
        if ($name === '' || mb_strlen($name) > self::MAX_NAME || !$dateObj || $dateObj->format('Y-m-d') !== $date) return ['error' => 'ข้อมูลการแจ้งเตือนไม่ถูกต้อง'];
        if ($amount < 0 || $amount > 999999999.99 || !is_finite($amount)) return ['error' => 'จำนวนเงินไม่ถูกต้อง'];
        if (!in_array($cycle, self::BILLING_CYCLES, true)) return ['error' => 'รอบบิลหรือจำนวนวันแจ้งเตือนไม่ถูกต้อง'];

        return [
            'name'          => $name,
            'amount'        => $amount,
            'billing_cycle' => $cycle,
            'next_due_date' => $date,
            'remind_days'   => $remindDays,
            'is_active'     => (int)Request::input('is_active', 1),
            'notes'         => Request::input('notes', ''),
        ];
    }
}
