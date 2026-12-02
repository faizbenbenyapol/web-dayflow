<?php
// =====================================================
// models/User.php
// =====================================================

class User
{
    /** Every value user_settings.theme accepts. */
    public const THEMES = ['light', 'dark', 'auto'];

    /** Palettes v1 offered and v2 removed. Old backups still name them. */
    public const LEGACY_THEMES = ['soft', 'lavender', 'ocean', 'peach'];

    /**
     * Every desk colour user_settings.desk accepts, with its light and dark
     * value. tokens.css draws the same values ([data-desk]); these are for
     * the browser's own bar (<meta name="theme-color">), which CSS cannot set.
     */
    public const DESKS = [
        'sage'   => ['#DCE8E0', '#151A18'],
        'sky'    => ['#DAE6F2', '#141A21'],
        'blush'  => ['#F2DEE4', '#1E1619'],
        'butter' => ['#F1E8CB', '#1C1A12'],
        'lilac'  => ['#E3DFF2', '#18161F'],
        'peach'  => ['#F3E1D2', '#1E1814'],
        'stone'  => ['#E6E5E1', '#18191A'],
    ];

    public static function findById(int $id): ?array
    {
        $stmt = DB::run(
            'SELECT id, username, email, display_name, avatar_path, created_at FROM users WHERE id = ?',
            [$id]
        );
        return $stmt->fetch() ?: null;
    }

    public static function findByEmail(string $email): ?array
    {
        $stmt = DB::run(
            'SELECT * FROM users WHERE email = ?',
            [$email]
        );
        return $stmt->fetch() ?: null;
    }

    public static function findByUsername(string $username): ?array
    {
        $stmt = DB::run(
            'SELECT * FROM users WHERE username = ?',
            [$username]
        );
        return $stmt->fetch() ?: null;
    }

    public static function findDemo(): ?array
    {
        $stmt = DB::run('SELECT id FROM users WHERE is_demo = 1 LIMIT 1');
        return $stmt->fetch() ?: null;
    }

    public static function create(string $username, string $email, string $password, string $displayName = ''): int
    {
        $hash = password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]);
        DB::run(
            'INSERT INTO users (username, email, password_hash, display_name) VALUES (?, ?, ?, ?)',
            [$username, $email, $hash, $displayName ?: $username]
        );
        $userId = (int)DB::conn()->lastInsertId();

        // Create default settings
        DB::run(
            'INSERT INTO user_settings (user_id, theme, timezone) VALUES (?, ?, ?)',
            [$userId, 'light', 'Asia/Bangkok']
        );

        return $userId;
    }

    public static function updateProfile(int $userId, string $displayName, string $email): bool
    {
        $stmt = DB::run(
            'UPDATE users SET display_name = ?, email = ?, updated_at = NOW() WHERE id = ?',
            [$displayName, $email, $userId]
        );
        return $stmt->rowCount() > 0;
    }

    public static function updatePassword(int $userId, string $newPassword): bool
    {
        $hash = password_hash($newPassword, PASSWORD_BCRYPT, ['cost' => 12]);
        $stmt = DB::run(
            'UPDATE users SET password_hash = ?, updated_at = NOW() WHERE id = ?',
            [$hash, $userId]
        );
        return $stmt->rowCount() > 0;
    }

    public static function updateAvatar(int $userId, string $path): void
    {
        DB::run('UPDATE users SET avatar_path = ? WHERE id = ?', [$path, $userId]);
    }

    public static function verifyPassword(string $password, string $hash): bool
    {
        return password_verify($password, $hash);
    }

    /**
     * The stored hash for one account, or null if there is none.
     *
     * findById() deliberately leaves the hash out — its result is handed to
     * views and to Auth::login() — so callers that need to check a password
     * ask for it explicitly.
     */
    public static function passwordHash(int $id): ?string
    {
        $hash = DB::run('SELECT password_hash FROM users WHERE id = ?', [$id])->fetchColumn();
        return is_string($hash) && $hash !== '' ? $hash : null;
    }

    public static function emailExists(string $email, int $excludeId = 0): bool
    {
        $stmt = DB::run(
            'SELECT id FROM users WHERE email = ? AND id != ?',
            [$email, $excludeId]
        );
        return (bool)$stmt->fetch();
    }

    public static function usernameExists(string $username): bool
    {
        $stmt = DB::run('SELECT id FROM users WHERE username = ?', [$username]);
        return (bool)$stmt->fetch();
    }

    public static function getSettings(int $userId): array
    {
        $stmt = DB::run('SELECT * FROM user_settings WHERE user_id = ?', [$userId]);
        return $stmt->fetch() ?: ['user_id' => $userId, 'theme' => 'light', 'timezone' => 'Asia/Bangkok'];
    }

    public static function updateTheme(int $userId, string $theme): void
    {
        DB::run(
            'INSERT INTO user_settings (user_id, theme) VALUES (?, ?)
             ON DUPLICATE KEY UPDATE theme = VALUES(theme)',
            [$userId, $theme]
        );
    }

    public static function updateDesk(int $userId, string $desk): void
    {
        DB::run(
            'INSERT INTO user_settings (user_id, desk) VALUES (?, ?)
             ON DUPLICATE KEY UPDATE desk = VALUES(desk)',
            [$userId, $desk]
        );
    }

    public static function updateDayColor(int $userId, bool $on): void
    {
        DB::run(
            'INSERT INTO user_settings (user_id, day_color) VALUES (?, ?)
             ON DUPLICATE KEY UPDATE day_color = VALUES(day_color)',
            [$userId, $on ? 1 : 0]
        );
    }

    public static function updateTimezone(int $userId, string $tz): void
    {
        DB::run(
            'INSERT INTO user_settings (user_id, timezone) VALUES (?, ?)
             ON DUPLICATE KEY UPDATE timezone = VALUES(timezone)',
            [$userId, $tz]
        );
    }

    /**
     * บันทึกค่าเริ่มของวันแจ้งเตือนล่วงหน้า (กิจกรรมใหม่ / รายจ่ายประจำใหม่)
     *
     * สร้างแถว user_settings ให้ถ้ายังไม่มี เหมือนตัวเขียนค่าอื่น ๆ ของผู้ใช้
     * ค่าว่างหมายถึงไม่แจ้งเตือนเป็นค่าเริ่ม
     *
     * @param int $userId เจ้าของค่าเริ่ม
     * @param string $event CSV ที่ผ่าน ReminderDays::normalize แล้ว
     * @param string $sub CSV ที่ผ่าน ReminderDays::normalize แล้ว
     */
    public static function updateReminderDefaults(int $userId, string $event, string $sub): void
    {
        DB::run(
            'INSERT INTO user_settings (user_id, event_remind_default, subscription_remind_default) VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE event_remind_default = VALUES(event_remind_default), subscription_remind_default = VALUES(subscription_remind_default)',
            [$userId, $event, $sub]
        );
    }

    /**
     * ค่าเริ่มของวันแจ้งเตือนที่ผู้ใช้บันทึกไว้
     *
     * ไม่มีแถว user_settings หรือค่าเป็น NULL จะคืนค่าเริ่มของระบบ
     * ('0,1' สำหรับกิจกรรมใหม่ และ '1,3' สำหรับรายจ่ายประจำใหม่)
     *
     * @param int $userId เจ้าของค่าเริ่ม
     * @return array{event: string, subscription: string} CSV ของแต่ละแบบ
     */
    public static function reminderDefaults(int $userId): array
    {
        $row = DB::run(
            'SELECT event_remind_default, subscription_remind_default FROM user_settings WHERE user_id = ?',
            [$userId]
        )->fetch() ?: [];

        return [
            'event'        => (string)($row['event_remind_default'] ?? '0,1'),
            'subscription' => (string)($row['subscription_remind_default'] ?? '1,3'),
        ];
    }

    public static function updateHiddenMenus(int $userId, ?string $hiddenMenus): void
    {
        DB::run(
            'INSERT INTO user_settings (user_id, hidden_menus) VALUES (?, ?)
             ON DUPLICATE KEY UPDATE hidden_menus = VALUES(hidden_menus)',
            [$userId, $hiddenMenus]
        );
    }

    public static function updateMenuOrder(int $userId, string $menuOrder): void
    {
        DB::run(
            'INSERT INTO user_settings (user_id, menu_order) VALUES (?, ?)
             ON DUPLICATE KEY UPDATE menu_order = VALUES(menu_order)',
            [$userId, $menuOrder]
        );
    }

    /**
     * บันทึกการจัดเมนู (ชื่อหมวด หมวดของเมนู) ของผู้ใช้ สร้างแถว user_settings ถ้ายังไม่มี
     * @param string|null $menuLayout JSON ที่ผ่าน AppMenus::layout() แล้ว หรือ null = กลับค่าตั้งต้น
     */
    public static function updateMenuLayout(int $userId, ?string $menuLayout): void
    {
        DB::run(
            'INSERT INTO user_settings (user_id, menu_layout) VALUES (?, ?)
             ON DUPLICATE KEY UPDATE menu_layout = VALUES(menu_layout)',
            [$userId, $menuLayout]
        );
    }

    /** The two places in the phone's bottom bar, as a JSON list of menu keys (or NULL for the defaults). */
    public static function updateMobileTabs(int $userId, ?string $mobileTabs): void
    {
        DB::run(
            'INSERT INTO user_settings (user_id, mobile_tabs) VALUES (?, ?)
             ON DUPLICATE KEY UPDATE mobile_tabs = VALUES(mobile_tabs)',
            [$userId, $mobileTabs]
        );
    }

    public static function updateTelegramSettings(int $userId, ?string $botToken, ?string $chatId, ?string $notifyEvents): void
    {
        if ($botToken === null || trim($botToken) === '') {
            $existing = self::getSettings($userId);
            $botToken = (string)($existing['telegram_bot_token'] ?? '');
        } else {
            $botToken = 'tg1:' . appEncrypt(trim($botToken));
        }
        DB::run(
            'INSERT INTO user_settings (user_id, telegram_bot_token, telegram_chat_id, telegram_notify_events) VALUES (?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE telegram_bot_token = VALUES(telegram_bot_token), telegram_chat_id = VALUES(telegram_chat_id), telegram_notify_events = VALUES(telegram_notify_events)',
            [$userId, $botToken, $chatId, $notifyEvents]
        );
    }

    public static function decryptTelegramToken(?string $stored): string
    {
        if (!$stored) return '';
        if (str_starts_with($stored, 'tg1:')) {
            return appDecrypt(substr($stored, 4));
        }
        // Backward compatibility for tokens saved before encryption was added.
        return $stored;
    }

    public static function deleteAccount(int $userId): bool
    {
        // ล้างข้อความ assignee เดิมก่อนลบ เพราะ FK nulls assignee_user_id แต่ข้อความยังคงอยู่
        DB::run('UPDATE project_tasks SET assignee = NULL WHERE assignee_user_id = ?', [$userId]);
        // CASCADE on FK will remove child rows
        $stmt = DB::run('DELETE FROM users WHERE id = ?', [$userId]);
        return $stmt->rowCount() > 0;
    }
}
