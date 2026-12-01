<?php
// =====================================================
// cron.php — Time-based notifications (Telegram + Web Push)
// Run this file via CLI (Cron Job)
// =====================================================

if (!defined('ROOT')) define('ROOT', __DIR__);

require_once ROOT . '/config/config.php';
require_once ROOT . '/config/database.php';
require_once ROOT . '/core/TelegramService.php';
require_once ROOT . '/core/WebPush.php';
require_once ROOT . '/core/NotificationDigest.php';
require_once ROOT . '/core/Recurrence.php';
require_once ROOT . '/models/User.php';
require_once ROOT . '/models/AccountData.php';
require_once ROOT . '/core/DemoReset.php';
require_once ROOT . '/models/PushSubscription.php';
require_once ROOT . '/models/Task.php';
require_once ROOT . '/models/FileTransfer.php';

// Security check: production is CLI-only. The web endpoint is intentionally
// disabled because this job sends private Telegram notifications.
$isCli = (php_sapi_name() === 'cli');
if (!$isCli) {
    http_response_code(403);
    die("Cron is CLI-only.\n");
}

// ลบการส่งไฟล์ที่หมดอายุและที่อัปโหลดค้าง พร้อมไฟล์บนดิสก์ (เฟส 3 REQ-19, EDGE-7)
// ทำก่อนการแจ้งเตือน ซึ่งอาจจบสคริปต์ก่อนถึงท้ายไฟล์
echo 'File transfers removed: ' . FileTransfer::cleanup() . "\n";

// ลบรหัสจำอุปกรณ์ที่หมดอายุของทุกบัญชี (RememberToken::issue ลบเฉพาะของคนที่กลับมาใช้)
echo 'Expired remember tokens removed: '
    . DB::run('DELETE FROM remember_tokens WHERE expires_at < NOW()')->rowCount() . "\n";

// --- Helpers ---
// Declared up here rather than at the bottom: these are conditional
// declarations, which PHP does not hoist, and the push pass below calls
// them.
if (!function_exists('shouldNotify')) {
    function shouldNotify(int $userId, string $type, int $id, string $refDate): bool {
        $exists = DB::run("
            SELECT 1 FROM telegram_cron_logs 
            WHERE item_type = ? AND item_id = ? AND reference_date = ?
        ", [$type, $id, $refDate])->fetchColumn();
        return !$exists;
    }
}

if (!function_exists('logNotification')) {
    function logNotification(int $userId, string $type, int $id, string $refDate): void {
        DB::run("
            INSERT IGNORE INTO telegram_cron_logs (user_id, item_type, item_id, reference_date) 
            VALUES (?, ?, ?, ?)
        ", [$userId, $type, $id, $refDate]);
    }
}


echo "Starting DayFlow Cron Job...\n";

// The tables this job uses come from scripts/migrate.php, which a deploy
// runs before starting the worker.

// 0. Demo account: put it back as the owner left it, once a night after 03:00.
//    Skipped until a snapshot exists (php scripts/demo-reset.php --snapshot).
if ((int)date('G') >= 3 && DemoReset::hasSnapshot() && ($demo = User::findDemo())) {
    $demoId = (int)$demo['id'];
    if (shouldNotify($demoId, 'demo_reset', $demoId, date('Y-m-d'))) {
        try {
            $restored = DemoReset::restore($demoId);
            logNotification($demoId, 'demo_reset', $demoId, date('Y-m-d'));
            echo 'Demo account reset (' . array_sum($restored) . " rows).\n";
        } catch (Throwable $e) {
            echo 'Demo reset failed: ' . $e->getMessage() . "\n";
        }
    }
}

// 0.5. ลบการแจ้งเตือนในแอปที่เก่ากว่า 30 วัน (ก่อนส่วน Telegram ที่จบก่อนเมื่อไม่มีใครตั้งบอท)
require_once ROOT . '/models/Notification.php';
$purged = Notification::purgeOld();
if ($purged > 0) echo "Notifications: removed {$purged} older than " . Notification::KEEP_DAYS . " days.
";

// 1. Web Push digest.
//
// This runs before the Telegram section because that one returns early when no
// account has a bot configured, and browser notifications do not depend on it.
//
// One digest per account per day: the cron fires every few minutes, and a
// notification on every run would be unusable. The existing cron log gives the
// per-day dedupe for free — item_type 'push' with the user id as item_id.
if (WebPush::isConfigured()) {
    $pushUsers = DB::run('SELECT DISTINCT user_id FROM push_subscriptions')->fetchAll(PDO::FETCH_COLUMN);
    $pushSent = 0;

    foreach ($pushUsers as $pushUserId) {
        $pushUserId = (int)$pushUserId;
        $today = date('Y-m-d');

        if (!shouldNotify($pushUserId, 'push', $pushUserId, $today)) continue;
        if (NotificationDigest::pendingFor($pushUserId) === []) continue;

        $result = PushSubscription::notifyUser($pushUserId);
        if ($result['sent'] > 0) {
            logNotification($pushUserId, 'push', $pushUserId, $today);
            $pushSent += $result['sent'];
        }
        if ($result['removed'] > 0) {
            echo "Removed {$result['removed']} expired push subscription(s) for user {$pushUserId}.
";
        }
    }

    echo "Web push: {$pushSent} notification(s) sent.
";
} else {
    echo "Web push: VAPID keys not configured, skipping.
";
}

// 1.5. Task reminders (Telegram + Web Push wake-up).
//
// Runs after the digest block because the Telegram section below returns
// early when nobody has configured a bot, and push users still need this.
$due = Task::dueReminders();
$reminderSent = 0;
$reminderSkipped = 0;
$reminderUserIds = [];
$allReminderIds = [];
$now = time();

foreach ($due as $reminder) {
    $allReminderIds[] = (int)$reminder['id'];
    $remindTime = strtotime((string)$reminder['remind_at']);

    if ($remindTime < $now - 3600) {
        $reminderSkipped++;
        continue;
    }

    $userId = (int)$reminder['user_id'];
    // แจ้งเตือนตรงเวลาทุกรายการต้องปลุกเบราว์เซอร์ของผู้ใช้ ไม่ขึ้นกับ Telegram
    $reminderUserIds[$userId] = true;
    $reminderSent++;

    $timeStr = date('H:i', $remindTime) . ' น.';
    $msg = TelegramService::card(
        '🔔',
        'เตือนงาน',
        (string)$reminder['title'],
        [['🕗', $timeStr]],
        '/tasks#task-' . (int)$reminder['id']
    );

    try {
        $ok = TelegramService::sendNotification($userId, 'reminder', $msg);
        if (!$ok) {
            echo "Task reminder Telegram failed for user {$userId}.\n";
        }
    } catch (Throwable $e) {
        // หนึ่งรายการเตือนผิดพลาดไม่ควรหยุดรายการอื่นหรือการ mark
        echo "Task reminder failed for user {$userId}: " . $e->getMessage() . "\n";
    }
}

// mark ทุกแถวที่เลือกไว้ ไม่ว่าจะส่งหรือข้าม
Task::markReminded($allReminderIds);

if (WebPush::isConfigured() && !empty($reminderUserIds)) {
    foreach (array_keys($reminderUserIds) as $reminderUserId) {
        $result = PushSubscription::notifyUser($reminderUserId);
        if ($result['removed'] > 0) {
            echo "Removed {$result['removed']} expired push subscription(s) for user {$reminderUserId}.\n";
        }
    }
}

echo "Task reminders: {$reminderSent} sent, {$reminderSkipped} skipped (over 1 hour late).\n";

// 2. Fetch users with valid Telegram settings
$users = DB::run("
    SELECT user_id, telegram_bot_token, telegram_chat_id, telegram_notify_events, timezone 
    FROM user_settings 
    WHERE telegram_bot_token != '' AND telegram_chat_id != ''
")->fetchAll();

if (empty($users)) {
    echo "No users configured for Telegram.\n";
    return;
}

$sentCount = 0;

foreach ($users as $u) {
    $u['telegram_bot_token'] = User::decryptTelegramToken($u['telegram_bot_token']);
    if ($u['telegram_bot_token'] === '') continue;
    $userId = (int)$u['user_id'];
    $eventsStr = $u['telegram_notify_events'] ?: '{}';
    $events = json_decode($eventsStr, true) ?: [];

    // Check if user has disabled notifications for specific types
    $notifyPlanner = !isset($events['event_reminder']) || $events['event_reminder'];
    $notifyDue = !isset($events['due']) || $events['due'];
    $notifySub = !isset($events['subscription_due']) || $events['subscription_due'];
    $notifyOverdue = !isset($events['overdue']) || $events['overdue'];

    // Get user's timezone (fallback to system default if not set/invalid)
    $tzName = $u['timezone'] ?: 'Asia/Bangkok';
    try {
        $tz = new DateTimeZone($tzName);
    } catch (Exception $e) {
        $tz = new DateTimeZone('Asia/Bangkok');
    }

    $userTodayObj = new DateTime('now', $tz);
    $today = $userTodayObj->format('Y-m-d');

    $userTomorrowObj = clone $userTodayObj;
    $userTomorrowObj->modify('+1 day');
    $tomorrow = $userTomorrowObj->format('Y-m-d');

    // --- A. Planner Events (calendar_events) ---
    if ($notifyPlanner) {
        // กิจกรรมครั้งเดียวดูจากวันที่เริ่ม ส่วนกิจกรรมซ้ำต้องดึงมาขยาย occurrence เอง
        $evs = DB::run("
            SELECT id, title, start_datetime, repeat_rule, repeat_until
            FROM calendar_events
            WHERE user_id = ?
              AND (
                (repeat_rule = 'none' AND DATE(start_datetime) IN (?, ?))
                OR (repeat_rule <> 'none'
                    AND start_datetime < DATE_ADD(?, INTERVAL 1 DAY)
                    AND (repeat_until IS NULL OR repeat_until >= ?))
              )
        ", [$userId, $today, $tomorrow, $tomorrow, $today])->fetchAll();

        $weekdays = [
            'Sun' => 'อาทิตย์', 'Mon' => 'จันทร์', 'Tue' => 'อังคาร', 'Wed' => 'พุธ',
            'Thu' => 'พฤหัสบดี', 'Fri' => 'ศุกร์', 'Sat' => 'เสาร์',
        ];

        foreach ($evs as $ev) {
            $occurrences = Recurrence::occurrenceDateTimes(
                (string)$ev['start_datetime'],
                (string)$ev['repeat_rule'],
                $ev['repeat_until'] !== null ? (string)$ev['repeat_until'] : null,
                $today,
                $tomorrow
            );

            foreach ($occurrences as $date => $startAt) {
                if (!shouldNotify($userId, 'planner', (int)$ev['id'], $date)) continue;

                $isToday = ($date === $today);
                $dayLabel = $isToday ? 'วันนี้' : 'พรุ่งนี้';
                $weekday = $weekdays[date('D', strtotime($date))] ?? '';
                $lines = [
                    ['🕗', date('H:i', strtotime($startAt)) . ' น.'],
                    ['📍', trim($weekday . ' ' . TelegramService::formatThaiDate($date))],
                ];

                $rule = (string)$ev['repeat_rule'];
                if ($rule !== 'none') {
                    $repeat = Recurrence::label($rule);
                    if ($ev['repeat_until'] !== null && $ev['repeat_until'] !== '') {
                        $repeat .= ' ถึง ' . TelegramService::formatThaiDate((string)$ev['repeat_until']);
                    }
                    $lines[] = ['🔁', $repeat];
                }

                $msg = TelegramService::card('📅', "กิจกรรม{$dayLabel}", (string)$ev['title'], $lines, '/planner');
                TelegramService::sendMessage($u['telegram_bot_token'], $u['telegram_chat_id'], $msg);
                logNotification($userId, 'planner', (int)$ev['id'], $date);
                $sentCount++;
            }
        }
    }

    // --- B. Tasks (Personal Tasks) ---
    if ($notifyDue) {
        $tasks = DB::run("
            SELECT id, title, due_date 
            FROM tasks 
            WHERE user_id = ? AND status != 'done' AND due_date IN (?, ?)
        ", [$userId, $today, $tomorrow])->fetchAll();

        foreach ($tasks as $t) {
            $isToday = ($t['due_date'] === $today);
            $dayLabel = $isToday ? 'วันนี้' : 'พรุ่งนี้';

            if (shouldNotify($userId, 'task', $t['id'], $t['due_date'])) {
                $dueDate = TelegramService::formatThaiDate((string)$t['due_date']);
                $msg = TelegramService::card(
                    '📌',
                    "งานครบกำหนด{$dayLabel}",
                    (string)$t['title'],
                    [['📅', $dueDate]],
                    '/tasks#task-' . (int)$t['id']
                );
                TelegramService::sendMessage($u['telegram_bot_token'], $u['telegram_chat_id'], $msg);
                logNotification($userId, 'task', (int)$t['id'], (string)$t['due_date']);
                $sentCount++;
            }
        }
    }

    // --- C. Project Tasks ---
    if ($notifyDue) {
        // Only fetch project tasks where the project is not completed and task is not done
        $pTasks = DB::run("
            SELECT pt.id, pt.project_id, pt.title, pt.due_date, p.name as project_name
            FROM project_tasks pt
            JOIN projects p ON pt.project_id = p.id
            WHERE pt.user_id = ? AND pt.status != 'Done' AND pt.due_date IN (?, ?) AND p.status != 'Completed'
        ", [$userId, $today, $tomorrow])->fetchAll();

        foreach ($pTasks as $pt) {
            $isToday = ($pt['due_date'] === $today);
            $dayLabel = $isToday ? 'วันนี้' : 'พรุ่งนี้';

            if (shouldNotify($userId, 'project_task', $pt['id'], $pt['due_date'])) {
                $dueDate = TelegramService::formatThaiDate((string)$pt['due_date']);
                $msg = TelegramService::card(
                    '📌',
                    "งานโปรเจคครบกำหนด{$dayLabel}",
                    (string)$pt['title'],
                    [
                        ['📁', (string)$pt['project_name']],
                        ['📅', $dueDate],
                    ],
                    '/projects?project=' . (int)$pt['project_id']
                );
                TelegramService::sendMessage($u['telegram_bot_token'], $u['telegram_chat_id'], $msg);
                logNotification($userId, 'project_task', (int)$pt['id'], (string)$pt['due_date']);
                $sentCount++;
            }
        }
    }

    // --- D. Overdue tasks summary (once per day) ---
    if ($notifyOverdue) {
        $overdueCount = (int)DB::run("
            SELECT COUNT(*) FROM tasks
            WHERE user_id = ? AND status = 'open' AND due_date IS NOT NULL AND due_date < ?
        ", [$userId, $today])->fetchColumn();

        if ($overdueCount > 0 && shouldNotify($userId, 'overdue', $userId, $today)) {
            $overdueTitles = DB::run("
                SELECT title FROM tasks
                WHERE user_id = ? AND status = 'open' AND due_date IS NOT NULL AND due_date < ?
                ORDER BY due_date ASC, id ASC LIMIT 5
            ", [$userId, $today])->fetchAll(PDO::FETCH_COLUMN);

            $lines = [];
            foreach ($overdueTitles as $title) {
                $lines[] = ['⚠️', (string)$title];
            }

            $msg = TelegramService::card(
                '⚠️',
                'งานเกินกำหนด',
                'มีงานเกินกำหนด ' . $overdueCount . ' รายการ',
                $lines,
                '/tasks'
            );
            TelegramService::sendMessage($u['telegram_bot_token'], $u['telegram_chat_id'], $msg);
            logNotification($userId, 'overdue', $userId, $today);
            $sentCount++;
        }
    }

    // --- E. Subscriptions (Alerts) ---
    if ($notifySub) {
        // Fetch active subscriptions where next_due_date <= today + alert_days
        $subs = DB::run("
            SELECT id, name, next_due_date, alert_days, amount
            FROM subscriptions
            WHERE user_id = ? AND is_active = 1
        ", [$userId])->fetchAll();

        foreach ($subs as $sub) {
            $dueTime = strtotime($sub['next_due_date']);
            $alertTime = strtotime("-{$sub['alert_days']} days", $dueTime);
            $nowTime = strtotime($today);

            // If today is on or after the alert date, and before or on the due date
            if ($nowTime >= $alertTime && $nowTime <= $dueTime) {
                // If we haven't notified for this specific due date cycle
                if (shouldNotify($userId, 'subscription', $sub['id'], $sub['next_due_date'])) {
                    $formattedDate = TelegramService::formatThaiDate((string)$sub['next_due_date']);
                    $msg = TelegramService::card(
                        '💳',
                        'บิลใกล้ถึงกำหนดชำระ',
                        (string)$sub['name'],
                        [
                            ['📅', $formattedDate],
                            ['💰', '฿' . number_format((float)$sub['amount'], 2)],
                        ],
                        '/subscriptions',
                        'รอการชำระ'
                    );
                    TelegramService::sendMessage($u['telegram_bot_token'], $u['telegram_chat_id'], $msg);
                    logNotification($userId, 'subscription', (int)$sub['id'], (string)$sub['next_due_date']);
                    $sentCount++;
                }
            }
        }
    }
}

echo "Done! Sent {$sentCount} notifications.\n";
