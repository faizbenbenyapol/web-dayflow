<?php
// =====================================================
// tests/integration/subscription_reminders_test.php
//
// วันแจ้งเตือนของรายจ่ายประจำ: เก็บ/อ่านผ่าน API, alert_days ที่คำนวณจากค่ามากที่สุด
// และกฎ dueReminders ที่ cron ใช้ตัดสินว่าจะแจ้งบิลอะไรในวันนี้
// =====================================================

declare(strict_types=1);

// ชุดนี้เรียกโมเดลตรง ๆ จึงโหลด DB และคลาสที่ต้องใช้เอง
require_once ROOT . '/config/database.php';
require_once ROOT . '/models/Subscription.php';

/**
 * คืน id ของผู้ใช้ทดสอบกลางที่ run.php ล็อกอินไว้
 */
function subscriptionReminderUserId(): int
{
    return (int)DB::run(
        'SELECT id FROM users WHERE username = ?',
        ['dayflow_test_user']
    )->fetchColumn();
}

test('subscription reminder days are normalized and drive alert_days', function (TestClient $client): void {
    $title = 'บิลทดสอบ ' . TEST_RUN_ID;
    $due   = date('Y-m-d', strtotime('+30 days'));

    $created = $client->post('/api/subscriptions', [
        'name'          => $title,
        'amount'        => 250,
        'billing_cycle' => 'monthly',
        'next_due_date' => $due,
        'remind_days'   => ['7', '3', '9'],
    ]);
    assertSame(201, $created['status'], 'subscription creation failed: ' . $created['body']);

    $sub = $client->json($created)['subscription'];
    assertSame('3,7', $sub['remind_days'], 'unknown day 9 is dropped and the rest sorted');
    assertSame(7, (int)$sub['alert_days'], 'alert_days keeps the largest chosen day');

    $updated = $client->request('PUT', '/api/subscriptions/' . (int)$sub['id'], [
        'name'          => $title,
        'amount'        => 250,
        'billing_cycle' => 'monthly',
        'next_due_date' => $due,
        'remind_days'   => [],
    ]);
    assertSame(200, $updated['status'], 'subscription update failed: ' . $updated['body']);

    $stored = DB::run(
        'SELECT remind_days, alert_days FROM subscriptions WHERE id = ? AND user_id = ?',
        [(int)$sub['id'], subscriptionReminderUserId()]
    )->fetch();
    assertSame('', $stored['remind_days'], 'unticking every day stores an empty CSV');
    assertSame(0, (int)$stored['alert_days'], 'and alert_days drops to zero');
});

test('subscription dueReminders fires each lead on the right day', function (TestClient $client): void {
    $userId = subscriptionReminderUserId();
    $today  = date('Y-m-d');
    $plus   = static fn(int $days): string => date('Y-m-d', strtotime('+' . $days . ' days'));

    $base = [
        'amount'        => 300,
        'billing_cycle' => 'monthly',
    ];

    // บิลอีก 3 วัน ติ๊ก 1 และ 3: วันนี้ต้องได้เฉพาะ lead 3
    $three = $client->post('/api/subscriptions', $base + [
        'name'          => 'บิลอีกสามวัน ' . TEST_RUN_ID,
        'next_due_date' => $plus(3),
        'remind_days'   => ['1', '3'],
    ]);
    assertSame(201, $three['status'], 'three-day subscription creation failed: ' . $three['body']);
    $threeId = (int)$client->json($three)['subscription']['id'];

    // บิลที่ไม่ติ๊กวันไหนเลยต้องไม่โผล่
    $silent = $client->post('/api/subscriptions', $base + [
        'name'          => 'บิลไม่แจ้งเตือน ' . TEST_RUN_ID,
        'next_due_date' => $plus(3),
        'remind_days'   => [],
    ]);
    assertSame(201, $silent['status'], 'silent subscription creation failed: ' . $silent['body']);
    $silentId = (int)$client->json($silent)['subscription']['id'];

    // บิลที่ปิดใช้งานแล้วถึงจะอีก 1 วันและติ๊ก 1 ก็ต้องไม่แจ้ง
    $inactive = $client->post('/api/subscriptions', $base + [
        'name'          => 'บิลปิดใช้งาน ' . TEST_RUN_ID,
        'next_due_date' => $plus(1),
        'remind_days'   => ['1'],
    ]);
    assertSame(201, $inactive['status'], 'inactive subscription creation failed: ' . $inactive['body']);
    $inactiveId = (int)$client->json($inactive)['subscription']['id'];
    $client->request('PUT', '/api/subscriptions/' . $inactiveId, $base + [
        'name'          => 'บิลปิดใช้งาน ' . TEST_RUN_ID,
        'next_due_date' => $plus(1),
        'remind_days'   => ['1'],
        'is_active'     => 0,
    ]);

    $items = Subscription::dueReminders($userId, $today);

    $mine = array_values(array_filter(
        $items,
        static fn(array $item): bool => (int)$item['subscription']['id'] === $threeId
    ));
    assertSame(1, count($mine), 'one bill due in three days should yield exactly one reminder today');
    assertSame(3, $mine[0]['lead_days'], 'only the 3-day lead is due today');
    assertSame($plus(3), $mine[0]['date'], 'the reminder is for the bill three days ahead');
    assertNotContains(1, array_column($mine, 'lead_days'), 'the 1-day lead is not due yet');

    $silentItems = array_values(array_filter(
        $items,
        static fn(array $item): bool => (int)$item['subscription']['id'] === $silentId
    ));
    assertSame(0, count($silentItems), 'a bill with no reminder days never fires');

    $inactiveItems = array_values(array_filter(
        $items,
        static fn(array $item): bool => (int)$item['subscription']['id'] === $inactiveId
    ));
    assertSame(0, count($inactiveItems), 'an inactive bill never fires');
});
