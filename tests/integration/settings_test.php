<?php
// =====================================================
// tests/integration/settings_test.php
//
// ค่าเริ่มของวันแจ้งเตือนล่วงหน้า (REQ-6): บันทึกผ่าน API แล้วหน้าแพลนเนอร์
// และหน้ารายจ่ายประจำต้องส่งค่าเริ่มนั้นไปให้ฟอร์มสร้างใหม่ด้วย
// =====================================================

declare(strict_types=1);

// ชุดนี้เรียก DB ตรงเพื่อตรวจค่าที่บันทึก จึงโหลดเอง
require_once ROOT . '/config/database.php';

/**
 * คืน id ของผู้ใช้ทดสอบกลางที่ run.php ล็อกอินไว้
 */
function settingsReminderUserId(): int
{
    return (int)DB::run(
        'SELECT id FROM users WHERE username = ?',
        ['dayflow_test_user']
    )->fetchColumn();
}

test('reminder defaults save, and both forms render them', function (TestClient $client): void {
    $userId = settingsReminderUserId();
    $client->get('/settings');

    $response = $client->post('/api/settings/reminder-defaults', [
        'event_remind_default'        => ['7', '3', '9'],
        'subscription_remind_default' => [],
    ]);
    assertSame(200, $response['status'], 'saving the defaults failed: ' . substr($response['body'], 0, 300));

    $saved = $client->json($response);
    assertSame(true, $saved['ok'] ?? null, 'the endpoint says it saved');
    assertSame('3,7', $saved['event_remind_default'] ?? null, 'unknown days are dropped and the rest sorted');
    assertSame('', $saved['subscription_remind_default'] ?? null, 'ticking nothing means no reminder by default');

    $stored = DB::run(
        'SELECT event_remind_default, subscription_remind_default FROM user_settings WHERE user_id = ?',
        [$userId]
    )->fetch();
    assertSame('3,7', $stored['event_remind_default'] ?? null, 'the planner default is stored');
    assertSame('', $stored['subscription_remind_default'] ?? null, 'an empty default is stored as an empty string');

    assertStringContains(
        'data-remind-default="3,7"',
        $client->get('/planner')['body'],
        'the planner form carries the saved default'
    );
    assertStringContains(
        'data-remind-default=""',
        $client->get('/subscriptions')['body'],
        'the subscriptions form carries the empty default'
    );

    // CSV arrives just as well as an array, and the page re-renders the new value.
    assertSame(200, $client->post('/api/settings/reminder-defaults', [
        'event_remind_default'        => '7,1,2',
        'subscription_remind_default' => '3',
    ])['status']);
    assertStringContains('data-remind-default="1,7"', $client->get('/planner')['body'], 'a CSV body is normalized too');

    // Leave the shared test account on the factory defaults for later suites.
    assertSame(200, $client->post('/api/settings/reminder-defaults', [
        'event_remind_default'        => ['0', '1'],
        'subscription_remind_default' => ['1', '3'],
    ])['status']);
});
