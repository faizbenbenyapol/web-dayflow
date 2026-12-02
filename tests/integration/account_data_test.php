<?php
// =====================================================
// tests/integration/account_data_test.php
//
// Personal backup: what export writes must be exactly what import restores,
// references between rows must survive the fresh ids an import hands out, and
// a file may only ever replace the sections it actually carries.
// =====================================================

declare(strict_types=1);

// ชุดนี้รันเดี่ยวด้วย (TEST_ONLY=account_data) ได้ จึงโหลด DB เอง
require_once ROOT . '/config/database.php';

function accountClient(string $label): TestClient
{
    $client = new TestClient(TEST_BASE_URL);
    $client->login('acct_' . $label . '_' . TEST_RUN_ID, 'TestPass123!');
    return $client;
}

function accountImport(TestClient $client, array $data): array
{
    $client->get('/settings');
    return $client->upload('/api/settings/import', 'file', 'backup.json', json_encode($data, JSON_UNESCAPED_UNICODE));
}

function accountExport(TestClient $client): array
{
    $response = $client->get('/api/settings/export');
    assertSame(200, $response['status'], 'export failed: ' . substr($response['body'], 0, 200));
    return $client->json($response);
}

/** Looks a row up by id in an exported table. */
function rowById(array $rows, mixed $id): ?array
{
    foreach ($rows as $row) {
        if ((string)($row['id'] ?? '') === (string)$id) return $row;
    }
    return null;
}

/**
 * One row in every section, with every kind of reference between them. The
 * ids are arbitrary: an import must never reuse them.
 */
function accountFixture(): array
{
    return [
        'format' => 'dayflow-export', 'version' => 2,
        'settings' => ['theme' => 'dark', 'day_color' => 0, 'timezone' => 'Asia/Tokyo', 'menu_order' => '["notes","tasks"]'],
        // daily_todos and quick_items from old backups are converted into tasks
        'tasks'               => [['id' => 9001, 'title' => 'งานสำรอง', 'quadrant' => 1, 'status' => 'open', 'remind_at' => '2099-01-01 09:00:00']],
        'task_subtasks'       => [['id' => 9023, 'task_id' => 9001, 'title' => 'ย่อยสำรอง', 'is_done' => 1, 'position' => 0]],
        'notes'               => [['id' => 9002, 'title' => 'โน้ตสำรอง']],
        'note_tags'           => [['id' => 9003, 'name' => 'แท็กสำรอง']],
        'note_blocks'         => [['id' => 9004, 'note_id' => 9002, 'type' => 'text', 'content' => 'บล็อกสำรอง', 'position' => 0]],
        'note_tag_relations'  => [['note_id' => 9002, 'tag_id' => 9003]],
        'calendar_events'     => [['id' => 9005, 'title' => 'นัดสำรอง', 'start_datetime' => '2026-10-01 09:00:00', 'end_datetime' => '2026-10-01 10:00:00']],
        'daily_todos'         => [['id' => 9006, 'todo_date' => '2026-10-01', 'title' => 'ทำสำรอง']],
        'exercise_categories' => [['id' => 9007, 'name' => 'หมวดสำรอง']],
        'workouts'            => [['id' => 9008, 'workout_date' => '2026-10-01', 'type' => 'หมวดสำรอง', 'duration_min' => 30]],
        'finance_categories'  => [['id' => 9009, 'name' => 'หมวดเงินสำรอง', 'type' => 'expense']],
        'finances'            => [['id' => 9010, 'type' => 'expense', 'amount' => '50.00', 'category_id' => 9009, 'txn_date' => '2026-10-01']],
        'subscriptions'       => [['id' => 9011, 'name' => 'สมาชิกสำรอง', 'amount' => '99.00', 'billing_cycle' => 'monthly', 'next_due_date' => '2026-10-15']],
        'dashboard_layout'    => [['id' => 9012, 'widget_key' => 'tasks', 'position' => 0, 'is_visible' => 1]],
        'food_notes'          => [['id' => 9013, 'name' => 'อาหารสำรอง', 'type' => 'food', 'reaction' => 'allergy']],
        'skills'              => [['id' => 'old-skill-uuid', 'name' => 'ทักษะสำรอง', 'target_hours' => 10, 'color' => '#3b82f6']],
        'skill_logs'          => [['id' => 'old-log-uuid', 'skill_id' => 'old-skill-uuid', 'start_time' => '2026-10-01 09:00:00', 'end_time' => '2026-10-01 10:00:00', 'duration_seconds' => 3600]],
        'focus_sessions'      => [['id' => 9014, 'task_id' => 9001, 'title' => 'โฟกัสสำรอง', 'duration_min' => 25, 'type' => 'work']],
        'habits'              => [['id' => 9015, 'name' => 'นิสัยสำรอง', 'target_days' => 7]],
        'habit_logs'          => [['id' => 9016, 'habit_id' => 9015, 'log_date' => '2026-10-01']],
        'quick_items'         => [['id' => 9017, 'content' => 'จดด่วนสำรอง']],
        'bookmarks'           => [['id' => 9018, 'title' => 'ลิงก์สำรอง', 'url' => 'https://example.com', 'category' => 'ทั่วไป']],
        'stock_transactions'  => [['id' => 9019, 'ticker' => 'AAPL', 'market' => 'US', 'side' => 'buy', 'quantity' => '1', 'price' => '100', 'fee' => '0', 'currency' => 'USD', 'txn_date' => '2026-10-01']],
        'stock_watchlists'    => [['id' => 9020, 'ticker' => 'MSFT', 'market' => 'US']],
        'stock_capital_flows' => [['id' => 9021, 'flow_type' => 'deposit', 'amount' => '1000', 'currency' => 'USD', 'flow_date' => '2026-10-01']],
        'ai_generations'      => [['id' => 9022, 'kind' => 'script', 'keyword' => 'สำรอง', 'status' => 'completed']],
    ];
}

// =====================================================

test('a backup restores every section into another account', function (TestClient $_c): void {
    $fixture = accountFixture();
    $tables = array_values(array_diff(array_keys($fixture), ['format', 'version', 'settings']));

    $first = accountClient('first');
    $response = accountImport($first, $fixture);
    assertSame(200, $response['status'], 'fixture import failed: ' . substr($response['body'], 0, 300));

    $imported = $first->json($response)['imported'] ?? [];
    assertSame(3, $imported['tasks'] ?? null, 'legacy rows should land as tasks');
    assertFalse(array_key_exists('daily_todos', $imported), 'daily_todos is not counted separately');
    assertFalse(array_key_exists('quick_items', $imported), 'quick_items is not counted separately');
    assertSame(count($tables), $first->json($response)['total'] ?? null, 'every fixture row should land once');

    $export = accountExport($first);
    assertSame(3, count($export['tasks'] ?? []), 'tasks include the converted rows');
    $titles = array_column($export['tasks'], 'title');
    assertContains('งานสำรอง', $titles, 'real task survives');
    assertContains('ทำสำรอง', $titles, 'daily todo becomes a task');
    assertContains('จดด่วนสำรอง', $titles, 'quick item becomes a task');
    $dueDates = array_column($export['tasks'], 'due_date');
    assertContains('2026-10-01', $dueDates, 'daily todo keeps its due date');

    // Round-trip through a second, unrelated account.
    $second = accountClient('second');
    assertSame(200, accountImport($second, $export)['status']);
    $restored = accountExport($second);

    assertSame(3, count($restored['tasks'] ?? []), 'tasks survive the round trip');
    assertFalse(array_key_exists('daily_todos', $restored), 'daily_todos no longer travels');
    assertFalse(array_key_exists('quick_items', $restored), 'quick_items no longer travels');
    foreach ($tables as $table) {
        if (in_array($table, ['tasks', 'daily_todos', 'quick_items'], true)) continue;
        assertSame(1, count($restored[$table] ?? []), "{$table} should survive the round trip");
    }
    foreach ($restored['tasks'] as $task) {
        assertFalse(array_key_exists('legacy_source', $task), 'legacy_source is not exported');
        assertFalse(array_key_exists('legacy_id', $task), 'legacy_id is not exported');
    }

    // Fresh ids everywhere, and every reference follows its parent.
    $note = $restored['notes'][0];
    assertFalse((string)$note['id'] === '9002', 'ids from the file must not be reused');
    assertSame((string)$note['id'], (string)$restored['note_blocks'][0]['note_id'], 'block → note');
    assertSame((string)$note['id'], (string)$restored['note_tag_relations'][0]['note_id'], 'tag link → note');
    assertSame((string)$restored['note_tags'][0]['id'], (string)$restored['note_tag_relations'][0]['tag_id'], 'tag link → tag');
    assertSame((string)$restored['finance_categories'][0]['id'], (string)$restored['finances'][0]['category_id'], 'finance → category');
    assertSame((string)$restored['habits'][0]['id'], (string)$restored['habit_logs'][0]['habit_id'], 'log → habit');
    $realTask = rowById($restored['tasks'], $restored['focus_sessions'][0]['task_id']);
    assertTrue($realTask !== null, 'focus → task');
    assertSame('งานสำรอง', $realTask['title'] ?? null, 'focus session points at the real task, not a converted legacy row');
    assertSame($restored['skills'][0]['id'], $restored['skill_logs'][0]['skill_id'], 'log → skill');
    assertFalse($restored['skills'][0]['id'] === 'old-skill-uuid', 'a UUID id is regenerated too');

    // งานย่อยและเวลาเตือนต้องเดินทางมาด้วย และชี้ไปที่งานที่สร้างใหม่
    $realTask = rowById($restored['tasks'], $restored['task_subtasks'][0]['task_id']);
    assertTrue($realTask !== null, 'subtask → task');
    assertSame('งานสำรอง', $realTask['title'] ?? null, 'subtask links to the restored task, not the old id');
    assertSame('ย่อยสำรอง', $restored['task_subtasks'][0]['title'] ?? null, 'subtask title survives');
    assertSame(1, (int)($restored['task_subtasks'][0]['is_done'] ?? 0), 'subtask done state survives');
    assertSame('2099-01-01 09:00:00', $realTask['remind_at'] ?? null, 'task reminder time survives');

    // And the restored note is really usable through the app.
    $blocks = $second->json($second->get('/api/notes/' . (int)$note['id'] . '/blocks'))['blocks'] ?? [];
    assertSame(['บล็อกสำรอง'], array_column($blocks, 'content'));
});

test('a bill from an old backup keeps reminding from its alert_days', function (TestClient $_c): void {
    $client = accountClient('sub_remind');
    $oldName = 'บิลเก่า ' . TEST_RUN_ID;
    $newName = 'บิลใหม่ ' . TEST_RUN_ID;

    $response = accountImport($client, ['subscriptions' => [
        // backup before reminder days: only alert_days travels
        ['name' => $oldName, 'amount' => '59.00', 'billing_cycle' => 'monthly', 'next_due_date' => '2026-10-15', 'alert_days' => 5],
        // a newer backup already carries the column, even as an empty choice
        ['name' => $newName, 'amount' => '39.00', 'billing_cycle' => 'monthly', 'next_due_date' => '2026-10-16', 'alert_days' => 7, 'remind_days' => ''],
    ]]);
    assertSame(200, $response['status'], 'the old backup should import: ' . substr($response['body'], 0, 300));

    $subs = accountExport($client)['subscriptions'] ?? [];
    $byName = static function (array $rows, string $name): ?array {
        foreach ($rows as $row) {
            if (($row['name'] ?? '') === $name) return $row;
        }
        return null;
    };

    $old = $byName($subs, $oldName);
    $new = $byName($subs, $newName);
    assertTrue($old !== null && $new !== null, 'both bills should survive the import');
    assertSame('3', $old['remind_days'] ?? null, 'alert_days 5 becomes the largest choice that fits: 3');
    assertSame('', $new['remind_days'] ?? null, 'a row that carries remind_days is imported as-is');
});

test('importing the same backup twice replaces instead of duplicating', function (TestClient $_c): void {
    $client = accountClient('twice');
    accountImport($client, accountFixture());
    accountImport($client, accountFixture());

    $export = accountExport($client);
    assertSame(3, count($export['tasks']), 'legacy rows become tasks, not duplicates');
    assertSame(1, count($export['note_blocks']));
    assertSame(1, count($export['habit_logs']));
});

test('only the sections in the file are replaced', function (TestClient $_c): void {
    $client = accountClient('partial');
    accountImport($client, accountFixture());

    $response = accountImport($client, ['bookmarks' => [
        ['title' => 'ใหม่ 1', 'url' => 'https://example.org/1', 'category' => 'x'],
        ['title' => 'ใหม่ 2', 'url' => 'https://example.org/2', 'category' => 'x'],
    ]]);
    assertSame(200, $response['status']);

    $export = accountExport($client);
    assertSame(['ใหม่ 1', 'ใหม่ 2'], array_column($export['bookmarks'], 'title'), 'bookmarks are replaced');
    assertSame(3, count($export['tasks']), 'tasks were not in the file and must be untouched');
    assertSame(1, count($export['food_notes']), 'food notes were not in the file and must be untouched');
    assertSame(1, count($export['skill_logs']), 'skill logs were not in the file and must be untouched');
});

test('a bad row rolls the whole import back', function (TestClient $_c): void {
    $client = accountClient('rollback');
    accountImport($client, accountFixture());

    $response = accountImport($client, [
        'tasks'     => [['title' => 'ใหม่', 'quadrant' => 1]],
        'finances'  => [['type' => 'expense', 'amount' => '1', 'txn_date' => 'ไม่ใช่วันที่']],
    ]);
    assertSame(422, $response['status'], 'a value the column refuses is the file\'s fault');
    assertStringContains('finances', $response['body'], 'the message names the section');

    $export = accountExport($client);
    $titles = array_column($export['tasks'], 'title');
    sort($titles);
    assertSame(['งานสำรอง', 'จดด่วนสำรอง', 'ทำสำรอง'], $titles, 'nothing may change on a failed import');
});

test('a file that is not a DayFlow backup is refused', function (TestClient $_c): void {
    $client = accountClient('refuse');

    assertSame(422, accountImport($client, ['format' => 'something-else', 'tasks' => []])['status'], 'wrong format');
    assertSame(422, accountImport($client, ['version' => 99, 'tasks' => []])['status'], 'newer version');
    assertSame(422, accountImport($client, ['hello' => 'world'])['status'], 'no known section');
});

test('settings travel, credentials do not', function (TestClient $_c): void {
    $client = accountClient('settings');
    accountImport($client, accountFixture());

    $settings = $client->json($client->get('/api/settings'))['settings'] ?? [];
    assertSame('dark', $settings['theme'] ?? null);
    assertSame(0, (int)($settings['day_color'] ?? 1), 'the weekday colour switch travels');
    assertSame('Asia/Tokyo', $settings['timezone'] ?? null);

    // An invalid value keeps the current one instead of failing the import.
    assertSame(200, accountImport($client, ['settings' => ['theme' => 'hacker', 'timezone' => 'Mars/Base']])['status']);
    $settings = $client->json($client->get('/api/settings'))['settings'] ?? [];
    assertSame('dark', $settings['theme'] ?? null);

    // v1 offered four more palettes. A backup that names one gets light, the
    // closest theme that still exists, rather than an error.
    assertSame(200, accountImport($client, ['settings' => ['theme' => 'ocean']])['status']);
    $settings = $client->json($client->get('/api/settings'))['settings'] ?? [];
    assertSame('light', $settings['theme'] ?? null);

    $export = accountExport($client);
    assertSame('dayflow-export', $export['format'] ?? null);
    assertSame(3, $export['version'] ?? null, 'new exports are version 3');
    assertFalse(array_key_exists('telegram_bot_token', $export['settings'] ?? []), 'no Telegram token');
    foreach (['user_ai_keys', 'user_stock_api_keys', 'remember_tokens', 'app_shares', 'files', 'projects', 'daily_todos', 'quick_items'] as $table) {
        assertFalse(array_key_exists($table, $export), "{$table} must not be exported");
    }
    assertFalse(array_key_exists('password_hash', $export['user'] ?? []), 'no password hash');
    foreach ($export['tasks'] ?? [] as $task) {
        assertFalse(array_key_exists('legacy_source', $task), 'no legacy_source in exported tasks');
        assertFalse(array_key_exists('legacy_id', $task), 'no legacy_id in exported tasks');
    }
});

test('converted legacy rows do not steal ids from real tasks', function (TestClient $_c): void {
    $client = accountClient('legacy_focus');
    $response = accountImport($client, [
        'format'         => 'dayflow-export',
        'version'        => 2,
        'tasks'          => [['id' => 5, 'title' => 'REAL TASK', 'quadrant' => 1, 'status' => 'open']],
        'daily_todos'    => [['id' => 5, 'todo_date' => '2026-11-01', 'title' => 'TODO FIVE', 'is_done' => 0, 'position' => 0]],
        'focus_sessions' => [['id' => 1, 'task_id' => 5, 'title' => 'focus', 'duration_min' => 25, 'type' => 'work']],
    ]);
    assertSame(200, $response['status']);

    $export = accountExport($client);
    $task = rowById($export['tasks'], $export['focus_sessions'][0]['task_id'] ?? null);
    assertTrue($task !== null, 'focus session should link to a task');
    assertSame('REAL TASK', $task['title'] ?? null, 'focus session must link to the real task, not the converted daily todo');
});

test('malformed legacy rows are rejected without PHP warnings', function (TestClient $_c): void {
    $client = accountClient('legacy_malformed');
    $response = accountImport($client, [
        'format'      => 'dayflow-export',
        'version'     => 2,
        'daily_todos' => [['title' => 'no id no date']],
        'quick_items' => [['content' => 'no id']],
    ]);
    assertSame(422, $response['status']);
    assertStringContains('daily_todos', $response['body']);

    $export = accountExport($client);
    assertSame([], $export['tasks'] ?? [], 'nothing is imported when legacy rows are invalid');
    assertFalse(array_key_exists('daily_todos', $export), 'daily_todos should not exist');
    assertFalse(array_key_exists('quick_items', $export), 'quick_items should not exist');
});

test('imported done tasks without completed_at get a fallback timestamp', function (TestClient $_c): void {
    $label = 'done_fallback';
    $client = accountClient($label);
    $username = 'acct_' . $label . '_' . TEST_RUN_ID;
    $keptCompletedAt = '2026-10-05 14:30:00';

    $response = accountImport($client, [
        'format'  => 'dayflow-export',
        'version' => 2,
        'tasks'   => [
            ['id' => 1, 'title' => 'Done no completed_at', 'quadrant' => 1, 'status' => 'done', 'updated_at' => '2026-10-03 08:00:00'],
            ['id' => 2, 'title' => 'Done with completed_at', 'quadrant' => 1, 'status' => 'done', 'completed_at' => $keptCompletedAt, 'updated_at' => '2026-10-04 08:00:00'],
        ],
    ]);
    assertSame(200, $response['status'], 'import should succeed: ' . substr($response['body'], 0, 300));

    $userId = (int)DB::run('SELECT id FROM users WHERE username = ?', [$username])->fetchColumn();
    $rows = DB::run(
        'SELECT title, completed_at FROM tasks WHERE user_id = ? AND title LIKE ? ORDER BY title',
        [$userId, 'Done%']
    )->fetchAll();

    $byTitle = [];
    foreach ($rows as $row) {
        $byTitle[$row['title']] = $row['completed_at'];
    }

    assertTrue(isset($byTitle['Done no completed_at']) && $byTitle['Done no completed_at'] !== null, 'missing completed_at is filled from updated_at');
    assertSame('2026-10-03 08:00:00', $byTitle['Done no completed_at'] ?? null, 'uses updated_at when completed_at is missing');
    assertSame($keptCompletedAt, $byTitle['Done with completed_at'] ?? null, 'explicit completed_at must be preserved');
});

test('a backup without a tasks section does not wipe existing tasks', function (TestClient $_c): void {
    $client = accountClient('no_tasks_section');

    // สร้างงานเดิมของผู้ใช้ไว้ก่อน
    $client->post('/api/tasks', ['title' => 'Existing task ' . TEST_RUN_ID, 'quadrant' => 1]);

    // นำเข้าไฟล์สำรองเก่าที่มีแค่ quick_items ไม่มีส่วน tasks
    $response = accountImport($client, [
        'format'      => 'dayflow-export',
        'version'     => 2,
        'quick_items' => [['id' => 1, 'content' => 'Imported quick ' . TEST_RUN_ID, 'is_done' => 0]],
    ]);
    assertSame(200, $response['status'], 'import should succeed');

    $export = accountExport($client);
    $titles = array_column($export['tasks'] ?? [], 'title');
    assertContains('Existing task ' . TEST_RUN_ID, $titles, 'existing task must survive');
    assertContains('Imported quick ' . TEST_RUN_ID, $titles, 'quick item must become a task');
});

test('a backup whose tasks section is not an array returns 422 and leaves tasks untouched', function (TestClient $_c): void {
    $client = accountClient('tasks_not_array');
    $client->post('/api/tasks', ['title' => 'Keep me ' . TEST_RUN_ID, 'quadrant' => 1]);

    $response = accountImport($client, [
        'format'  => 'dayflow-export',
        'version' => 2,
        'tasks'   => 5,
    ]);
    assertSame(422, $response['status'], 'numeric tasks should be rejected');

    $export = accountExport($client);
    $titles = array_column($export['tasks'] ?? [], 'title');
    assertSame(['Keep me ' . TEST_RUN_ID], $titles, 'existing tasks must be untouched');
});

test('a backup with string tasks and quick_items returns 422 without crashing', function (TestClient $_c): void {
    $client = accountClient('tasks_string');
    $client->post('/api/tasks', ['title' => 'Keep me too ' . TEST_RUN_ID, 'quadrant' => 1]);

    $response = accountImport($client, [
        'format'      => 'dayflow-export',
        'version'     => 2,
        'tasks'       => 'abc',
        'quick_items' => [['id' => 1, 'content' => 'Quick ' . TEST_RUN_ID, 'is_done' => 0]],
    ]);
    assertSame(422, $response['status'], 'string tasks should be rejected');

    $export = accountExport($client);
    $titles = array_column($export['tasks'] ?? [], 'title');
    assertSame(['Keep me too ' . TEST_RUN_ID], $titles, 'existing tasks must be untouched');
});
