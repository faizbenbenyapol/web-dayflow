<?php
// =====================================================
// core/NotificationDigest.php — what is worth notifying about right now
//
// Shared by two callers: the cron decides whether to wake a browser at all,
// and the service worker asks for the same list to decide what to display.
// Keeping it in one place means the push and the notification always agree.
// =====================================================

// cron.php และ PushController โหลดไฟล์นี้โดยไม่มี autoloader จึงโหลดที่พึ่งพาเอง
require_once __DIR__ . '/ReminderDays.php';
require_once __DIR__ . '/../models/CalendarEvent.php';
require_once __DIR__ . '/../models/Subscription.php';

final class NotificationDigest
{
    /**
     * คืนรายการการแจ้งเตือนที่ควรแสดงให้ผู้ใช้เห็นตอนนี้
     *
     * @param int $userId รหัสผู้ใช้
     * @return array<int, array{title: string, body: string, url: string, tag: string}>
     */
    public static function pendingFor(int $userId): array
    {
        // การแจ้งเตือนในแอปที่ยังไม่อ่านภายใน 10 นาที (มอบหมายงาน ถูกกล่าวถึง ...) มาก่อนเรื่องอื่น
        require_once __DIR__ . '/../models/Notification.php';
        $items = Notification::pushItems($userId);

        // Reminders fired within the last hour, but not for reminders older
        // than two hours (those were skipped as too late).
        $reminders = DB::run(
            'SELECT id, title, remind_at
             FROM tasks
             WHERE user_id = ? AND status = "open"
               AND reminded_at >= NOW() - INTERVAL 1 HOUR
               AND remind_at >= NOW() - INTERVAL 2 HOUR
             ORDER BY remind_at DESC LIMIT 3',
            [$userId]
        )->fetchAll();

        foreach ($reminders as $task) {
            $items[] = [
                'title' => '🔔 ' . $task['title'],
                'body'  => 'เตือนเวลา ' . date('H:i', strtotime((string)$task['remind_at'])) . ' น.',
                'url'   => APP_URL . '/tasks#task-' . (int)$task['id'],
                'tag'   => 'task-remind-' . (int)$task['id'],
            ];
        }

        $overdue = (int)DB::run(
            'SELECT COUNT(*) FROM tasks
             WHERE user_id = ? AND status = "open" AND due_date IS NOT NULL AND due_date < CURDATE()',
            [$userId]
        )->fetchColumn();

        if ($overdue > 0) {
            $items[] = [
                'title' => 'มีงานเกินกำหนด ' . $overdue . ' รายการ',
                'body'  => 'เปิดดูรายการงานที่ค้างอยู่',
                'url'   => APP_URL . '/tasks',
                'tag'   => 'tasks-overdue',
            ];
        }

        $dueToday = (int)DB::run(
            'SELECT COUNT(*) FROM tasks
             WHERE user_id = ? AND status = "open" AND due_date = CURDATE()',
            [$userId]
        )->fetchColumn();

        if ($dueToday > 0) {
            $items[] = [
                'title' => 'งานครบกำหนดวันนี้ ' . $dueToday . ' รายการ',
                'body'  => 'อย่าลืมเคลียร์ก่อนหมดวัน',
                'url'   => APP_URL . '/tasks',
                'tag'   => 'tasks-today',
            ];
        }

        // วันนี้และ "ตอนนี้" ตามเขตเวลาของผู้ใช้ (ค่าตั้งต้น Asia/Bangkok เหมือน cron.php)
        // ใช้ค่าเดียวกันทั้งกิจกรรมและบิล เพื่อให้ Push ตรงกับ Telegram
        $tzName = DB::run(
            'SELECT timezone FROM user_settings WHERE user_id = ?',
            [$userId]
        )->fetchColumn();
        $tzName = is_string($tzName) && $tzName !== '' ? $tzName : 'Asia/Bangkok';

        try {
            $tz = new DateTimeZone($tzName);
        } catch (Exception $e) {
            $tz = new DateTimeZone('Asia/Bangkok');
        }

        $now   = new DateTime('now', $tz);
        $today = $now->format('Y-m-d');

        // กฎกลางเดียวกับ Telegram: วันที่ของรายการลบวันล่วงหน้าที่ติ๊กไว้ตรงกับวันนี้
        $subscriptions = Subscription::dueReminders($userId, $today);

        foreach (array_slice($subscriptions, 0, 3) as $reminder) {
            $subscription = $reminder['subscription'];
            $date         = (string)$reminder['date'];
            $lead         = (int)$reminder['lead_days'];

            $items[] = [
                'title' => 'บิล' . ReminderDays::label($lead) . ': ' . $subscription['name'],
                'body'  => 'ครบกำหนด ' . thaiDate($date) . ' · ฿' . number_format((float)$subscription['amount'], 2),
                'url'   => APP_URL . '/subscriptions',
                'tag'   => 'subscription-' . (int)$subscription['id'] . '-' . $date . '-' . $lead,
            ];
        }

        // กิจกรรมที่ยังไม่ถึงเวลาเริ่ม: รอบ "วันนี้" ของกิจกรรมที่เลยเวลาไปแล้ว
        // ไม่ต้องแจ้ง (EDGE-7) ยกเว้นกิจกรรมทั้งวันที่นับทั้งวัน
        $events = CalendarEvent::dueReminders($userId, $today);

        $eventItems = 0;
        foreach ($events as $reminder) {
            if ($eventItems >= 3) break;

            $event     = $reminder['event'];
            $date      = (string)$reminder['date'];
            $startAt   = (string)$reminder['start_at'];
            $lead      = (int)$reminder['lead_days'];
            $isAllDay  = (int)($event['is_all_day'] ?? 0) === 1;

            if ($lead === 0 && !$isAllDay && new DateTimeImmutable($startAt, $tz) < $now) {
                continue;
            }

            $body = $isAllDay ? 'ทั้งวัน' : 'เวลา ' . date('H:i', strtotime($startAt)) . ' น.';
            if ($lead > 0) $body .= ' · ' . thaiDate($date);

            $items[] = [
                'title' => 'กิจกรรม' . ReminderDays::label($lead) . ': ' . $event['title'],
                'body'  => $body,
                'url'   => APP_URL . '/planner',
                'tag'   => 'event-' . (int)$event['id'] . '-' . $date . '-' . $lead,
            ];
            $eventItems++;
        }

        return $items;
    }
}
