<?php
// =====================================================
// core/ReminderDays.php — ชุดวันที่ใช้แจ้งเตือนล่วงหน้า
//
// ใช้ร่วมกันระหว่างแพลนเนอร์และรายจ่ายประจำ: ค่าที่เก็บในฐานข้อมูลเป็น CSV
// เรียงจากน้อยไปมาก เช่น "0,1,7" ค่าว่างหมายถึงไม่แจ้งเตือนเลย
// =====================================================

final class ReminderDays
{
    /** วันที่อนุญาตให้เลือก (วันล่วงหน้าก่อนถึงรายการ) */
    public const CHOICES = [0, 1, 3, 7];

    /**
     * แปลงค่าที่รับมาเป็น CSV ที่ถูกต้อง
     *
     * รับได้ทั้ง array ของ int/string และ string CSV เช่น "7,1,9" แล้วเก็บเฉพาะ
     * ค่าที่อยู่ใน CHOICES, ตัดค่าซ้ำ, เรียงจากน้อยไปมาก คืน '' เมื่อไม่มีค่าเหลือ
     *
     * @param mixed $value array หรือ CSV string
     * @return string CSV เรียงแล้ว เช่น "1,7" หรือ '' เมื่อไม่มี
     */
    public static function normalize(mixed $value): string
    {
        if (is_string($value)) {
            $parts = $value === '' ? [] : explode(',', $value);
        } elseif (is_array($value)) {
            $parts = $value;
        } else {
            $parts = [];
        }

        $days = [];
        foreach ($parts as $part) {
            // ค่าที่ไม่ใช่ตัวเลขหรือตัวเลขแบบข้อความใช้ไม่ได้
            if (!is_int($part) && !is_string($part)) continue;

            $text = trim((string)$part);
            if ($text === '' || !preg_match('/^-?\d+$/', $text)) continue;

            $day = (int)$text;
            if (in_array($day, self::CHOICES, true)) $days[$day] = true;
        }

        $days = array_keys($days);
        sort($days);
        return implode(',', $days);
    }

    /**
     * แปลง CSV เป็นรายการ int ที่ผ่านการ normalize แล้ว
     *
     * @param string $csv ค่า CSV จากฐานข้อมูล
     * @return array<int, int> วันที่เรียงจากน้อยไปมาก
     */
    public static function parse(string $csv): array
    {
        $normalized = self::normalize($csv);
        if ($normalized === '') return [];

        return array_map('intval', explode(',', $normalized));
    }

    /**
     * ชื่อวันที่สำหรับแสดงในหัวข้อแจ้งเตือน
     *
     * @param int $lead จำนวนวันล่วงหน้า
     * @return string วันนี้ / พรุ่งนี้ / อีก N วัน
     */
    public static function label(int $lead): string
    {
        return match ($lead) {
            0       => 'วันนี้',
            1       => 'พรุ่งนี้',
            default => 'อีก ' . $lead . ' วัน',
        };
    }

    /**
     * แปลงจำนวนวันแจ้งเตือนแบบเดิม (subscriptions.alert_days) เป็นวันเดียวใน CHOICES
     *
     * เลือกค่ามากที่สุดที่ไม่เกินจำนวนเดิม เช่น 14→7, 5→3, 3→3, 2→1, 0→0
     * ใช้ตอนนำเข้า backup เก่าที่มี alert_days แต่ยังไม่มี remind_days (EDGE-8)
     * ให้รายจ่ายประจำยังแจ้งเตือนต่อได้ ไม่เงียบหายหลังอัปเดต
     *
     * @param int $alertDays จำนวนวันแจ้งเตือนเดิม (ค่าติดลบถือเป็น 0)
     * @return string ค่าเดียวใน CHOICES เช่น "3" หรือ "0"
     */
    public static function fromAlertDays(int $alertDays): string
    {
        $best = 0;
        foreach (self::CHOICES as $day) {
            if ($day <= $alertDays && $day > $best) $best = $day;
        }
        return (string)$best;
    }
}
