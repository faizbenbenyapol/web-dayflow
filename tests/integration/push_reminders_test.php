<?php
// =====================================================
// tests/integration/push_reminders_test.php
//
// Web Push ต้องใช้กฎวันแจ้งเตือนเดียวกับ Telegram ทั้งกิจกรรมและบิล
// ชุดนี้สร้างข้อมูลจริงแล้วอ่านรายการที่ service worker ได้จาก /api/push/pending
// =====================================================

declare(strict_types=1);

// ชุดนี้ล้างข้อมูลทดสอบตรง ๆ จึงโหลด DB เอง
require_once ROOT . '/config/database.php';

/**
 * คืน id ของผู้ใช้ทดสอบกลางที่ run.php ล็อกอินไว้
 */
function pushReminderUserId(): int
{
    return (int)DB::run(
        'SELECT id FROM users WHERE username = ?',
        ['dayflow_test_user']
    )->fetchColumn();
}

/**
 * ล้างรายการที่มีวันแจ้งเตือนของผู้ใช้ทดสอบก่อนสร้างชุดใหม่
 *
 * digest จำกัดกิจกรรมและบิลอย่างละ 3 รายการ ข้อมูลค้างจากรอบก่อนหน้า
 * จะดันรายการที่เพิ่งสร้างตกหล่นได้
 */
function pushReminderClearBoard(): void
{
    $userId = pushReminderUserId();
    DB::run("DELETE FROM calendar_events WHERE user_id = ? AND remind_days <> ''", [$userId]);
    DB::run("DELETE FROM subscriptions WHERE user_id = ? AND remind_days <> ''", [$userId]);
}

/**
 * รายการที่ service worker ใช้แสดงผลตอนนี้
 *
 * @return array<int, array{title: string, body: string, url: string, tag: string}>
 */
function pushReminderItems(TestClient $client): array
{
    $data = $client->json($client->get('/api/push/pending'));
    return $data['items'] ?? [];
}

/**
 * รายการทั้งหมดที่ tag ขึ้นต้นด้วยค่าที่กำหนด
 *
 * @param array<int, array{title: string, body: string, url: string, tag: string}> $items
 * @return array<int, array{title: string, body: string, url: string, tag: string}>
 */
function pushReminderByTagPrefix(array $items, string $prefix): array
{
    return array_values(array_filter(
        $items,
        static fn(array $item): bool => str_starts_with($item['tag'], $prefix)
    ));
}

test('push events follow the shared reminder days', function (TestClient $client): void {
    pushReminderClearBoard();

    $today    = date('Y-m-d');
    $tomorrow = date('Y-m-d', strtotime('+1 day'));
    $prefix   = 'push-event-' . TEST_RUN_ID;
    $created  = [];

    try {
        // (a) กิจกรรมพรุ่งนี้ 09:00 ติ๊กก่อน 1 วัน ต้องอยู่ในรายการวันนี้
        $tomorrowTitle = $prefix . ' พรุ่งนี้';
        $createdTomorrow = $client->post('/api/planner/events', [
            'title'          => $tomorrowTitle,
            'start_datetime' => $tomorrow . ' 09:00:00',
            'is_all_day'     => 0,
            'remind_days'    => ['1'],
        ]);
        assertSame(201, $createdTomorrow['status'], 'tomorrow event creation failed: ' . $createdTomorrow['body']);
        $tomorrowId = (int)$client->json($createdTomorrow)['event']['id'];
        $created[] = $tomorrowId;

        // (b) กิจกรรมพรุ่งนี้แต่ไม่ติ๊กวันไหนเลย ต้องไม่อยู่
        $silentTitle = $prefix . ' ไม่ติ๊ก';
        $createdSilent = $client->post('/api/planner/events', [
            'title'          => $silentTitle,
            'start_datetime' => $tomorrow . ' 11:00:00',
            'is_all_day'     => 0,
            'remind_days'    => [],
        ]);
        assertSame(201, $createdSilent['status'], 'silent event creation failed: ' . $createdSilent['body']);
        $silentId = (int)$client->json($createdSilent)['event']['id'];
        $created[] = $silentId;

        // (e) กิจกรรมทั้งวันของวันนี้ ติ๊กวันนี้ ต้องอยู่ตลอดทั้งวัน
        $allDayTitle = $prefix . ' ทั้งวัน';
        $createdAllDay = $client->post('/api/planner/events', [
            'title'          => $allDayTitle,
            'start_datetime' => $today . ' 00:00:00',
            'is_all_day'     => 1,
            'remind_days'    => ['0'],
        ]);
        assertSame(201, $createdAllDay['status'], 'all-day event creation failed: ' . $createdAllDay['body']);
        $allDayId = (int)$client->json($createdAllDay)['event']['id'];
        $created[] = $allDayId;

        // (f) กิจกรรมวันนี้ที่เลยเวลาเริ่มไปแล้ว (ไม่ใช่ทั้งวัน) ต้องไม่อยู่ (EDGE-7)
        $pastTitle = $prefix . ' เลยเวลา';
        $createdPast = $client->post('/api/planner/events', [
            'title'          => $pastTitle,
            'start_datetime' => $today . ' 00:00:01',
            'is_all_day'     => 0,
            'remind_days'    => ['0'],
        ]);
        assertSame(201, $createdPast['status'], 'past event creation failed: ' . $createdPast['body']);
        $pastId = (int)$client->json($createdPast)['event']['id'];
        $created[] = $pastId;

        $items = pushReminderItems($client);

        $tomorrowItems = array_values(array_filter(
            $items,
            static fn(array $item): bool => $item['tag'] === 'event-' . $tomorrowId . '-' . $tomorrow . '-1'
        ));
        assertSame(1, count($tomorrowItems), 'an event tomorrow with the 1-day lead should be pushed today');
        assertSame('กิจกรรมพรุ่งนี้: ' . $tomorrowTitle, $tomorrowItems[0]['title']);
        assertSame('เวลา 09:00 น. · ' . thaiDate($tomorrow), $tomorrowItems[0]['body']);

        assertSame([], pushReminderByTagPrefix($items, 'event-' . $silentId . '-'),
            'an event with no reminder days is never pushed');

        $allDayItems = array_values(array_filter(
            $items,
            static fn(array $item): bool => $item['tag'] === 'event-' . $allDayId . '-' . $today . '-0'
        ));
        assertSame(1, count($allDayItems), 'an all-day event today still counts after its start time');
        assertSame('กิจกรรมวันนี้: ' . $allDayTitle, $allDayItems[0]['title']);
        assertSame('ทั้งวัน', $allDayItems[0]['body']);

        assertSame([], pushReminderByTagPrefix($items, 'event-' . $pastId . '-'),
            'a timed event whose start time has passed is not pushed');
    } finally {
        foreach ($created as $id) {
            $client->request('DELETE', '/api/planner/events/' . $id, []);
        }
    }
});

test('push subscriptions follow the shared reminder days', function (TestClient $client): void {
    pushReminderClearBoard();

    $due    = date('Y-m-d', strtotime('+3 days'));
    $base   = [
        'amount'        => 300,
        'billing_cycle' => 'monthly',
        'next_due_date' => $due,
    ];
    $prefix = 'push-bill-' . TEST_RUN_ID;
    $created = [];

    try {
        // (c) บิลอีก 3 วันติ๊กก่อน 3 วัน ต้องอยู่ในรายการวันนี้
        $threeName = $prefix . ' อีกสามวัน';
        $createdThree = $client->post('/api/subscriptions', $base + [
            'name'        => $threeName,
            'remind_days' => ['3'],
        ]);
        assertSame(201, $createdThree['status'], 'three-day subscription creation failed: ' . $createdThree['body']);
        $threeId = (int)$client->json($createdThree)['subscription']['id'];
        $created[] = $threeId;

        // (d) บิลอีก 3 วันติ๊กแค่ก่อน 1 วัน ต้องยังไม่อยู่ (รอบนั้นคือมะรืน)
        $oneName = $prefix . ' อีกหนึ่งวัน';
        $createdOne = $client->post('/api/subscriptions', $base + [
            'name'        => $oneName,
            'remind_days' => ['1'],
        ]);
        assertSame(201, $createdOne['status'], 'one-day subscription creation failed: ' . $createdOne['body']);
        $oneId = (int)$client->json($createdOne)['subscription']['id'];
        $created[] = $oneId;

        $items = pushReminderItems($client);

        $threeItems = array_values(array_filter(
            $items,
            static fn(array $item): bool => $item['tag'] === 'subscription-' . $threeId . '-' . $due . '-3'
        ));
        assertSame(1, count($threeItems), 'a bill due in three days with the 3-day lead should be pushed today');
        assertSame('บิลอีก 3 วัน: ' . $threeName, $threeItems[0]['title']);
        assertSame('ครบกำหนด ' . thaiDate($due) . ' · ฿300.00', $threeItems[0]['body']);

        assertSame([], pushReminderByTagPrefix($items, 'subscription-' . $oneId . '-'),
            'the 1-day lead is not due yet');
    } finally {
        foreach ($created as $id) {
            $client->request('DELETE', '/api/subscriptions/' . $id, []);
        }
    }
});
