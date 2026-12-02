<?php
// =====================================================
// tests/integration/event_reminders_test.php
//
// วันแจ้งเตือนของกิจกรรมแพลนเนอร์: เก็บ/อ่านผ่าน API และกฎ dueReminders
// ที่ cron ใช้ตัดสินว่าจะแจ้งเตือนอะไรในวันนี้
// =====================================================

declare(strict_types=1);

// ชุดนี้เรียกโมเดลตรง ๆ จึงโหลด DB และคลาสที่ต้องใช้เอง
require_once ROOT . '/config/database.php';
require_once ROOT . '/models/CalendarEvent.php';

/**
 * คืน id ของผู้ใช้ทดสอบกลางที่ run.php ล็อกอินไว้
 */
function reminderTestUserId(): int
{
    return (int)DB::run(
        'SELECT id FROM users WHERE username = ?',
        ['dayflow_test_user']
    )->fetchColumn();
}

test('planner reminder days are normalized on create and cleared on update', function (TestClient $client): void {
    $start = (new DateTimeImmutable('first day of next month'))->setTime(10, 0);
    $title = 'ตรวจวันแจ้งเตือน ' . TEST_RUN_ID;

    $created = $client->post('/api/planner/events', [
        'title'          => $title,
        'start_datetime' => $start->format('Y-m-d H:i:s'),
        'is_all_day'     => 0,
        'remind_days'    => ['7', '1', '9'],
    ]);
    assertSame(201, $created['status'], 'event creation failed: ' . $created['body']);

    $event = $client->json($created)['event'];
    assertSame('1,7', $event['remind_days'], 'unknown day 9 is dropped and the rest sorted');

    $month = $client->json($client->get(
        '/api/planner/events?year=' . $start->format('Y') . '&month=' . (int)$start->format('n')
    ));
    $readBack = array_values(array_filter(
        $month['events'] ?? [],
        static fn(array $e): bool => (int)$e['id'] === (int)$event['id']
    ));
    assertSame(1, count($readBack), 'the new event should be in its month');
    assertSame('1,7', $readBack[0]['remind_days'], 'reading the event back keeps its reminder days');

    $updated = $client->request('PUT', '/api/planner/events/' . (int)$event['id'], [
        'title'          => $title,
        'start_datetime' => $start->format('Y-m-d H:i:s'),
        'is_all_day'     => 0,
        'remind_days'    => [],
    ]);
    assertSame(200, $updated['status'], 'event update failed: ' . $updated['body']);

    $stored = DB::run(
        'SELECT remind_days FROM calendar_events WHERE id = ? AND user_id = ?',
        [(int)$event['id'], reminderTestUserId()]
    )->fetchColumn();
    assertSame('', $stored, 'unticking every day stores an empty CSV');
});

test('dueReminders fires each lead on the right day', function (TestClient $client): void {
    $userId = reminderTestUserId();
    $today  = date('Y-m-d');
    $plus   = static fn(int $days): string => date('Y-m-d', strtotime('+' . $days . ' days'));

    // กิจกรรมครั้งเดียวอีก 7 วัน ติ๊ก 1 และ 7: วันนี้ต้องได้เฉพาะ lead 7
    $seven = $client->post('/api/planner/events', [
        'title'          => 'อีกเจ็ดวัน ' . TEST_RUN_ID,
        'start_datetime' => $plus(7) . ' 09:00:00',
        'is_all_day'     => 0,
        'remind_days'    => ['1', '7'],
    ]);
    assertSame(201, $seven['status'], 'seven-day event creation failed: ' . $seven['body']);
    $sevenId = (int)$client->json($seven)['event']['id'];

    // กิจกรรมที่ไม่ติ๊กวันไหนเลยต้องไม่โผล่
    $silent = $client->post('/api/planner/events', [
        'title'          => 'ไม่แจ้งเตือน ' . TEST_RUN_ID,
        'start_datetime' => $plus(7) . ' 11:00:00',
        'is_all_day'     => 0,
        'remind_days'    => [],
    ]);
    assertSame(201, $silent['status'], 'silent event creation failed: ' . $silent['body']);
    $silentId = (int)$client->json($silent)['event']['id'];

    // กิจกรรมรายสัปดาห์ที่ occurrence ถัดไปอีก 3 วัน ติ๊ก 3
    $weekly = $client->post('/api/planner/events', [
        'title'          => 'ทุกสัปดาห์อีกสามวัน ' . TEST_RUN_ID,
        'start_datetime' => $plus(3) . ' 10:00:00',
        'is_all_day'     => 0,
        'repeat_rule'    => 'weekly',
        'remind_days'    => ['3'],
    ]);
    assertSame(201, $weekly['status'], 'weekly event creation failed: ' . $weekly['body']);
    $weeklyId = (int)$client->json($weekly)['event']['id'];

    $items = CalendarEvent::dueReminders($userId, $today);

    $mine = array_values(array_filter(
        $items,
        static fn(array $item): bool => (int)$item['event']['id'] === $sevenId
    ));
    assertSame(1, count($mine), 'one occurrence at +7 should yield exactly one reminder today');
    assertSame(7, $mine[0]['lead_days'], 'only the 7-day lead is due today');
    assertSame($plus(7), $mine[0]['date'], 'the reminder is for the occurrence seven days ahead');
    assertNotContains(1, array_column($mine, 'lead_days'), 'the 1-day lead is not due yet');

    $silentItems = array_values(array_filter(
        $items,
        static fn(array $item): bool => (int)$item['event']['id'] === $silentId
    ));
    assertSame(0, count($silentItems), 'an event with no reminder days never fires');

    $weeklyItems = array_values(array_filter(
        $items,
        static fn(array $item): bool => (int)$item['event']['id'] === $weeklyId
    ));
    assertSame(1, count($weeklyItems), 'the weekly occurrence three days ahead should fire once');
    assertSame(3, $weeklyItems[0]['lead_days'], 'it uses the 3-day lead');
    assertSame($plus(3), $weeklyItems[0]['date'], 'the date is the next weekly occurrence');
});
