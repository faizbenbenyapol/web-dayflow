<?php
// =====================================================
// tests/integration/telegram_notify_test.php — token ที่ส่งให้ Telegram
//
// ตรวจว่า sendNotification อ่าน token จากฐานข้อมูลแล้วถอดรหัสก่อนส่ง โดยดักที่ sendMessage ไม่ยิง API จริง
// =====================================================

declare(strict_types=1);

require_once ROOT . '/config/database.php';
require_once ROOT . '/models/User.php';
require_once ROOT . '/core/TelegramService.php';

/** TelegramService ที่จดค่าที่จะส่งไว้แทนการยิงออกเน็ต */
final class SpyTelegramService extends TelegramService
{
    /** @var list<string> token ที่ถูกส่งเข้ามาตามลำดับ */
    public static array $tokens = [];

    public static function sendMessage(string $botToken, string $chatId, string $message): bool
    {
        self::$tokens[] = $botToken;
        return true;
    }
}

/**
 * ตั้งค่า Telegram ของผู้ใช้ทดสอบชั่วคราว เรียก sendNotification แล้วคืนค่าเดิม
 * @param string $storedToken ค่าที่ใส่ลงคอลัมน์ telegram_bot_token ตรง ๆ
 * @param string|null $eventsJson ค่า JSON ของ telegram_notify_events หรือ null = เปิดทุกเหตุการณ์
 * @return array{0: bool, 1: list<string>} ผลที่คืน และ token ที่ถูกส่งออก
 */
function notifyWithStoredToken(string $storedToken, ?string $eventsJson = null): array
{
    $userId = (int)DB::run("SELECT id FROM users WHERE username = 'dayflow_test_user'")->fetchColumn();
    $before = User::getSettings($userId);

    DB::run(
        'INSERT INTO user_settings (user_id, telegram_bot_token, telegram_chat_id, telegram_notify_events) VALUES (?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE telegram_bot_token = VALUES(telegram_bot_token), telegram_chat_id = VALUES(telegram_chat_id), telegram_notify_events = VALUES(telegram_notify_events)',
        [$userId, $storedToken, '12345', $eventsJson]
    );
    SpyTelegramService::$tokens = [];

    try {
        $ok = SpyTelegramService::sendNotification($userId, 'reminder', 'test');
        return [$ok, SpyTelegramService::$tokens];
    } finally {
        DB::run(
            'UPDATE user_settings SET telegram_bot_token = ?, telegram_chat_id = ?, telegram_notify_events = ? WHERE user_id = ?',
            [$before['telegram_bot_token'] ?? '', $before['telegram_chat_id'] ?? '', $before['telegram_notify_events'] ?? null, $userId]
        );
    }
}

test('an encrypted bot token is decrypted before sending', function (): void {
    [$ok, $tokens] = notifyWithStoredToken('tg1:' . appEncrypt('111:plain-token'));

    assertTrue($ok);
    assertSame(['111:plain-token'], $tokens);
});

test('a token saved before encryption is sent unchanged', function (): void {
    [$ok, $tokens] = notifyWithStoredToken('222:legacy-token');

    assertTrue($ok);
    assertSame(['222:legacy-token'], $tokens);
});

test('a token that cannot be decrypted reports failure and sends nothing', function (): void {
    [$ok, $tokens] = notifyWithStoredToken('tg1:broken');

    assertFalse($ok);
    assertSame([], $tokens);
});

test('a disabled reminder toggle suppresses the message', function (): void {
    [$ok, $tokens] = notifyWithStoredToken('333:plain-token', '{"reminder":false}');

    assertTrue($ok);
    assertSame([], $tokens);
});
