<?php
// =====================================================
// models/CalendarEvent.php
// =====================================================

// cron.php และ test ที่เรียกโมเดลตรง ๆ ไม่มี autoloader จึงโหลดที่พึ่งพาเอง
require_once ROOT . '/core/Recurrence.php';
require_once ROOT . '/core/ReminderDays.php';

class CalendarEvent
{
    /**
     * กิจกรรมทั้งหมดที่แสดงในเดือนที่ระบุ โดยขยายชุดที่ทำซ้ำเป็นหนึ่งรายการ
     * ต่อหนึ่ง occurrence และแนบ remind_days ของกิจกรรมมาด้วย
     *
     * @param int $userId เจ้าของกิจกรรม
     * @param int $year   ปี ค.ศ.
     * @param int $month  เดือน 1-12
     * @return array<int, array> แถวกิจกรรมที่เรียงตามเวลาเริ่ม
     */
    public static function getForMonth(int $userId, int $year, int $month): array
    {
        $start = sprintf('%04d-%02d-01', $year, $month);
        $end   = date('Y-m-t', strtotime($start));
        $dayAfterEnd = date('Y-m-d', strtotime($end . ' +1 day'));

        // Two reads rather than one: non-repeating events are limited to the
        // month by index, while repeating ones have to be considered whatever
        // their start date, because the series may reach into this month.
        $rows = DB::run(
            'SELECT id, title, description, start_datetime, end_datetime, is_all_day, color,
                    repeat_rule, repeat_until, remind_days
             FROM calendar_events
             WHERE user_id = ?
               AND repeat_rule = "none"
               AND start_datetime >= ? AND start_datetime < ?
             ORDER BY start_datetime ASC',
            [$userId, $start, $dayAfterEnd]
        )->fetchAll();

        $repeating = DB::run(
            'SELECT id, title, description, start_datetime, end_datetime, is_all_day, color,
                    repeat_rule, repeat_until, remind_days
             FROM calendar_events
             WHERE user_id = ?
               AND repeat_rule <> "none"
               AND start_datetime < ?
               AND (repeat_until IS NULL OR repeat_until >= ?)
             ORDER BY start_datetime ASC',
            [$userId, $dayAfterEnd, $start]
        )->fetchAll();

        foreach ($repeating as $event) {
            $dates = Recurrence::occurrencesBetween(
                (string)$event['start_datetime'],
                (string)$event['repeat_rule'],
                $event['repeat_until'] ?? null,
                $start,
                $end
            );

            foreach ($dates as $date) {
                $rows[] = self::shiftToDate($event, $date);
            }
        }

        usort($rows, static fn(array $a, array $b): int => strcmp($a['start_datetime'], $b['start_datetime']));
        return $rows;
    }

    /**
     * Copies an event onto another day, keeping its time of day and duration.
     */
    private static function shiftToDate(array $event, string $date): array
    {
        $originalStart = new DateTimeImmutable((string)$event['start_datetime']);
        $newStart      = new DateTimeImmutable($date . ' ' . $originalStart->format('H:i:s'));

        // The stored start is kept alongside the shifted one: editing a series
        // must save against the original date, not whichever occurrence the
        // user happened to click.
        $event['series_start']    = $originalStart->format('Y-m-d H:i:s');
        $event['series_end']      = $event['end_datetime'] ?: null;
        $event['occurrence_date'] = $date;
        $event['is_occurrence']   = $date !== $originalStart->format('Y-m-d') ? 1 : 0;
        $event['start_datetime']  = $newStart->format('Y-m-d H:i:s');

        if (!empty($event['end_datetime'])) {
            $originalEnd = new DateTimeImmutable((string)$event['end_datetime']);
            $event['end_datetime'] = $newStart
                ->add($originalStart->diff($originalEnd))
                ->format('Y-m-d H:i:s');
        }

        return $event;
    }

    public static function getById(int $id, int $userId): ?array
    {
        return DB::run(
            'SELECT * FROM calendar_events WHERE id = ? AND user_id = ?',
            [$id, $userId]
        )->fetch() ?: null;
    }

    /**
     * สร้างกิจกรรมใหม่ของผู้ใช้ และคืน id ที่เพิ่งสร้าง
     *
     * remind_days ถูก normalize เป็น CSV ก่อนบันทึกเสมอ
     *
     * @param int   $userId เจ้าของกิจกรรม
     * @param array $data   ข้อมูลกิจกรรม (title, start_datetime, remind_days ฯลฯ)
     * @return int id ของกิจกรรมใหม่
     */
    public static function create(int $userId, array $data): int
    {
        DB::run(
            'INSERT INTO calendar_events (user_id, title, description, start_datetime, end_datetime,
                                          is_all_day, repeat_rule, repeat_until, color, remind_days)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $userId,
                $data['title'],
                $data['description'] ?? null,
                $data['start_datetime'],
                $data['end_datetime'] ?: null,
                (int)($data['is_all_day'] ?? 0),
                Recurrence::normalise($data['repeat_rule'] ?? 'none'),
                $data['repeat_until'] ?: null,
                $data['color'] ?? '#555555',
                ReminderDays::normalize($data['remind_days'] ?? ''),
            ]
        );
        return (int)DB::conn()->lastInsertId();
    }

    /**
     * แก้ไขกิจกรรมของผู้ใช้ และคืนว่าแถวถูกพบหรือไม่
     *
     * remind_days ถูก normalize เป็น CSV ก่อนบันทึกเสมอ
     *
     * @param int   $id     รหัสกิจกรรม
     * @param int   $userId เจ้าของกิจกรรม
     * @param array $data   ข้อมูลกิจกรรมชุดใหม่
     * @return bool true เมื่อพบแถวและบันทึกแล้ว
     */
    public static function update(int $id, int $userId, array $data): bool
    {
        $stmt = DB::run(
            'UPDATE calendar_events
             SET title = ?, description = ?, start_datetime = ?, end_datetime = ?, is_all_day = ?,
                 repeat_rule = ?, repeat_until = ?, color = ?, remind_days = ?
             WHERE id = ? AND user_id = ?',
            [
                $data['title'],
                $data['description'] ?? null,
                $data['start_datetime'],
                $data['end_datetime'] ?: null,
                (int)($data['is_all_day'] ?? 0),
                Recurrence::normalise($data['repeat_rule'] ?? 'none'),
                $data['repeat_until'] ?: null,
                $data['color'] ?? '#555555',
                ReminderDays::normalize($data['remind_days'] ?? ''),
                $id,
                $userId,
            ]
        );
        return $stmt->rowCount() > 0;
    }

    /**
     * รายการแจ้งเตือนของกิจกรรมที่ถึงกำหนดในวันนี้
     *
     * ดึงกิจกรรมของผู้ใช้ที่อาจมี occurrence ในช่วง [$today, $today+7] ด้วย
     * คำสั่งเดียว แล้วขยาย occurrence ของกิจกรรมซ้ำด้วย
     * Recurrence::occurrenceDateTimes สำหรับทุกวัน D และทุก lead L ใน
     * remind_days ที่ D - L = $today
     *
     * @param int    $userId เจ้าของกิจกรรม
     * @param string $today  วันที่ของวันนี้ (Y-m-d) ตามเขตเวลาของผู้ใช้
     * @return array<int, array{event: array, date: string, start_at: string, lead_days: int}>
     *         เรียงตามเวลาเริ่มของ occurrence
     */
    public static function dueReminders(int $userId, string $today): array
    {
        $to = (new DateTimeImmutable($today))->modify('+7 days')->format('Y-m-d');

        // กิจกรรมครั้งเดียวต้องเริ่มภายในหน้าต่าง กิจกรรมซ้ำต้องเริ่มก่อนสิ้นสุด
        // หน้าต่าง และยังไม่จบชุดก่อนวันนี้
        $rows = DB::run(
            "SELECT id, title, start_datetime, is_all_day, repeat_rule, repeat_until, remind_days
             FROM calendar_events
             WHERE user_id = ?
               AND remind_days <> ''
               AND (
                 (repeat_rule = 'none' AND DATE(start_datetime) BETWEEN ? AND ?)
                 OR (repeat_rule <> 'none'
                     AND start_datetime < DATE_ADD(?, INTERVAL 8 DAY)
                     AND (repeat_until IS NULL OR repeat_until >= ?))
               )",
            [$userId, $today, $to, $today, $today]
        )->fetchAll();

        $items = [];
        foreach ($rows as $event) {
            $leads = ReminderDays::parse((string)$event['remind_days']);
            if ($leads === []) continue;

            $occurrences = Recurrence::occurrenceDateTimes(
                (string)$event['start_datetime'],
                (string)$event['repeat_rule'],
                $event['repeat_until'] !== null ? (string)$event['repeat_until'] : null,
                $today,
                $to
            );

            foreach ($occurrences as $date => $startAt) {
                foreach ($leads as $lead) {
                    // วันของรายการลบจำนวนวันล่วงหน้าต้องตรงกับวันนี้
                    $reminderDate = (new DateTimeImmutable($date))
                        ->modify('-' . $lead . ' days')
                        ->format('Y-m-d');
                    if ($reminderDate !== $today) continue;

                    $items[] = [
                        'event'     => $event,
                        'date'      => $date,
                        'start_at'  => $startAt,
                        'lead_days' => $lead,
                    ];
                }
            }
        }

        usort(
            $items,
            static fn(array $a, array $b): int => strcmp((string)$a['start_at'], (string)$b['start_at'])
        );
        return $items;
    }

    public static function delete(int $id, int $userId): bool
    {
        return DB::run(
            'DELETE FROM calendar_events WHERE id = ? AND user_id = ?',
            [$id, $userId]
        )->rowCount() > 0;
    }
}
