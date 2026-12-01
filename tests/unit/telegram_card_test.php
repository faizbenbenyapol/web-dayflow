<?php
// =====================================================
// tests/unit/telegram_card_test.php — core/TelegramService.php การ์ดข้อความ
// =====================================================

declare(strict_types=1);

require_once ROOT . '/core/TelegramService.php';

test('card escapes user text and keeps Telegram tags', function (): void {
    $out = TelegramService::card(
        '📝',
        'โน้ตใหม่',
        'ชื่อ <script>&',
        [['📌', 'รายละเอียด <b>ไม่ใช่แท็ก</b> & มากกว่า']],
        '/notes'
    );

    assertStringContains('📝 <b>โน้ตใหม่</b>', $out);
    assertStringContains('<b>ชื่อ &lt;script&gt;&amp;</b>', $out);
    assertStringContains('📌 รายละเอียด &lt;b&gt;ไม่ใช่แท็ก&lt;/b&gt; &amp; มากกว่า', $out);
    assertFalse(str_contains($out, '<script>'), 'raw script tag must not survive');
});

test('card omits the link when path is null', function (): void {
    $out = TelegramService::card('🤖', 'ทดสอบ', 'พร้อมใช้งาน', [], null, 'ส่งจากหน้าตั้งค่า');

    assertFalse(str_contains($out, '<a href'), 'no link without a path');
    assertStringContains('ส่งจากหน้าตั้งค่า', $out);
});

test('card links to APP_URL and path when given', function (): void {
    $out = TelegramService::card('📅', 'กิจกรรมวันนี้', 'ประชุมทีม', [], '/planner');
    $href = htmlspecialchars(APP_URL . '/planner', ENT_QUOTES | ENT_HTML5, 'UTF-8');

    assertStringContains('<a href="' . $href . '">เปิดใน DayFlow →</a>', $out);
});

test('card renders the rule and one line per detail', function (): void {
    $out = TelegramService::card(
        '📅',
        'กิจกรรมวันนี้',
        'ประชุมทีม',
        [['🕗', '08:00 น.'], ['📍', 'อังคาร 01/12/2026']]
    );

    assertSame(
        "📅 <b>กิจกรรมวันนี้</b>\n"
        . "━━━━━━━━━━━━\n"
        . "<b>ประชุมทีม</b>\n"
        . "🕗 08:00 น.\n"
        . "📍 อังคาร 01/12/2026",
        $out
    );
});

test('formatThaiDate and formatThaiDateTime use day/month/Gregorian year', function (): void {
    assertSame('01/12/2026', TelegramService::formatThaiDate('2026-12-01'));
    assertSame('01/12/2026 08:05 น.', TelegramService::formatThaiDateTime('2026-12-01 08:05:00'));
    assertSame('-', TelegramService::formatThaiDate('not-a-date'));
});
