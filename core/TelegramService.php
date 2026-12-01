<?php
// core/TelegramService.php

class TelegramService
{
    /**
     * เหตุการณ์ทั้งหมดที่บันทึกได้ใน telegram_notify_events (ใช้กรองค่าจากหน้าตั้งค่า)
     */
    public const NOTIFY_EVENTS = [
        'project',
        'task',
        'note',
        'planner',
        'focus',
        'subscription',
        'reminder',
        'due',
        'overdue',
        'event_reminder',
        'subscription_due',
    ];

    /**
     * ส่งข้อความเข้า Telegram ของผู้ใช้ ถ้าตั้งค่าไว้และเปิดรับเหตุการณ์นั้น
     * @param string $event ชื่อเหตุการณ์ เช่น 'project', 'task', 'note'
     * @param string $message ข้อความรูปแบบ HTML
     * @return bool true = ส่งสำเร็จหรือตั้งใจข้าม, false = ส่งไม่สำเร็จหรือถอดรหัส token ไม่ได้
     */
    public static function sendNotification(int $userId, string $event, string $message): bool
    {
        require_once __DIR__ . '/../models/User.php';
        
        $settings = User::getSettings($userId);
        
        // Check if token and chat ID exist
        if (empty($settings['telegram_bot_token']) || empty($settings['telegram_chat_id'])) {
            return true; // Not configured, silently skip
        }
        
        // Check if event is enabled
        if (!empty($settings['telegram_notify_events'])) {
            $events = json_decode($settings['telegram_notify_events'], true);
            if (is_array($events) && isset($events[$event]) && $events[$event] == false) {
                return true; // Event is disabled by user
            }
        }
        
        // ในฐานข้อมูลเป็นค่าเข้ารหัส (tg1:) ต้องถอดก่อนส่งให้ Telegram
        $botToken = User::decryptTelegramToken($settings['telegram_bot_token']);
        if ($botToken === '') {
            return false;
        }

        return static::sendMessage($botToken, $settings['telegram_chat_id'], $message);
    }

    /**
     * Send a raw message using bot token and chat id.
     */
    public static function sendMessage(string $botToken, string $chatId, string $message): bool
    {
        $url = "https://api.telegram.org/bot" . $botToken . "/sendMessage";
        $data = [
            'chat_id' => $chatId,
            'text' => $message,
            'parse_mode' => 'HTML'
        ];

        // Try CURL first
        if (function_exists('curl_init')) {
            $ch = curl_init();
            curl_setopt($ch, CURLOPT_URL, $url);
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($data));
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_TIMEOUT, 5); 
            
            $response = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);

            return $httpCode === 200;
        }

        // Fallback to file_get_contents
        $options = [
            'http' => [
                'header'  => "Content-type: application/x-www-form-urlencoded\r\n",
                'method'  => 'POST',
                'content' => http_build_query($data),
                'timeout' => 5
            ]
        ];
        $context  = stream_context_create($options);
        $result = @file_get_contents($url, false, $context);
        
        return $result !== false;
    }

    /**
     * วันที่แบบ วัน/เดือน/ปี ค.ศ. สองหลัก เช่น 01/12/2026
     */
    public static function formatThaiDate(string $dateString): string
    {
        $time = strtotime($dateString);
        if (!$time) return '-';
        return date('d/m/Y', $time);
    }
    
    /**
     * วันและเวลาแบบ วัน/เดือน/ปี ค.ศ. สองหลัก พร้อมนาที เช่น 01/12/2026 08:00 น.
     */
    public static function formatThaiDateTime(string $dateString): string
    {
        $time = strtotime($dateString);
        if (!$time) return '-';
        return date('d/m/Y H:i', $time) . ' น.';
    }

    /**
     * สร้างการ์ดข้อความ Telegram: หัวข้อ ชื่อ รายละเอียดเป็นบรรทัด และลิงก์เปิดในแอป
     *
     * ข้อความที่ผู้ใช้พิมพ์ถูก escape ที่นี่ที่เดียว ผู้เรียกส่งข้อความดิบมา และใช้ได้เฉพาะแท็กที่ Telegram รองรับ
     *
     * @param string $icon อีโมจิหน้าหัวข้อ
     * @param string $heading หัวข้อการ์ด
     * @param string $name ชื่อรายการ (งาน กิจกรรม โน้ต ฯลฯ)
     * @param array<int, array{0: string, 1: string}> $lines คู่ [อีโมจิ, ข้อความ] ต่อบรรทัด
     * @param string|null $path path ในแอปสำหรับลิงก์ หรือ null = ไม่แสดงลิงก์
     * @param string|null $footer บรรทัดท้าย เช่น สถานะ
     * @return string ข้อความ HTML พร้อมส่งด้วย parse_mode=HTML
     */
    public static function card(string $icon, string $heading, string $name, array $lines, ?string $path = null, ?string $footer = null): string
    {
        $esc = static fn(string $text): string => htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        $out = $esc($icon) . ' <b>' . $esc($heading) . "</b>\n";
        $out .= "━━━━━━━━━━━━\n";

        if ($name !== '') {
            $out .= '<b>' . $esc($name) . "</b>\n";
        }

        foreach ($lines as $line) {
            $lineIcon = $esc($line[0]);
            $lineText = $esc($line[1]);
            $out .= ($lineIcon !== '' ? $lineIcon . ' ' : '') . $lineText . "\n";
        }

        if ($footer !== null && $footer !== '') {
            $out .= "\n" . $esc($footer) . "\n";
        }

        if ($path !== null) {
            $out .= "\n" . '<a href="' . $esc(APP_URL . $path) . '">เปิดใน DayFlow →</a>';
        } else {
            $out = rtrim($out, "\n");
        }

        return $out;
    }
}
