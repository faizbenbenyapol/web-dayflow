<?php
// =====================================================
// controllers/SettingsController.php — the settings page, profile, password, appearance and Telegram
// =====================================================

// Devices and two-factor sign-in are in AccountSecurityController; backup,
// restore and account deletion in AccountDataController.

class SettingsController
{
    public function index(): void
    {
        $pageTitle   = 'ตั้งค่า';
        $pageScript  = 'settings';
        $pageStyle   = 'settings';
        $pageStyleExtra = 'shares';
        $loadQrLib   = true; // the two-factor setup renders an otpauth QR code

        $userId   = Auth::userId();
        $user     = User::findById($userId);
        $settings = User::getSettings($userId);

        require_once ROOT . '/models/DashboardLayout.php';
        $layout   = DashboardLayout::getForUser($userId);

        require ROOT . '/views/layout/header.php';
        require ROOT . '/views/settings/index.php';
        require ROOT . '/views/layout/footer.php';
    }

    public function apiGet(): void
    {
        $userId   = Auth::userId();
        $user     = User::findById($userId);
        $settings = User::getSettings($userId);
        $settings['telegram_bot_token'] = !empty($settings['telegram_bot_token']) ? '••••••••' : '';
        Response::json(['user' => $user, 'settings' => $settings]);
    }

    public function apiProfile(): void
    {
        $userId      = Auth::userId();
        $displayName = Request::input('display_name', '');
        $email       = Request::input('email', '');

        if (empty($email) || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            Response::json(['error' => 'รูปแบบอีเมลไม่ถูกต้อง'], 422);
        }

        if (User::emailExists($email, $userId)) {
            Response::json(['error' => 'อีเมลนี้ถูกใช้งานแล้ว'], 422);
        }

        User::updateProfile($userId, $displayName ?: 'ผู้ใช้งาน', $email);

        // Update session display name
        $_SESSION['display_name'] = $displayName ?: 'ผู้ใช้งาน';

        Response::json(['ok' => true]);
    }

    public function apiPassword(): void
    {
        $userId  = Auth::userId();
        $current = Request::rawInput('current_password', '');
        $newPw   = Request::rawInput('new_password', '');
        $confirm = Request::rawInput('confirm_password', '');

        if (empty($current) || empty($newPw) || empty($confirm)) {
            Response::json(['error' => 'กรุณากรอกข้อมูลให้ครบ'], 422);
        }

        if ($newPw !== $confirm) {
            Response::json(['error' => 'รหัสผ่านใหม่ไม่ตรงกัน'], 422);
        }

        if (strlen($newPw) < 8) {
            Response::json(['error' => 'รหัสผ่านต้องมีอย่างน้อย 8 ตัวอักษร'], 422);
        }

        $hash = User::passwordHash($userId);
        if ($hash === null || !User::verifyPassword($current, $hash)) {
            Response::json(['error' => 'รหัสผ่านปัจจุบันไม่ถูกต้อง'], 401);
        }

        User::updatePassword($userId, $newPw);
        // A password change invalidates every remembered login on other devices.
        RememberToken::revokeAll($userId);
        setcookie(RememberToken::COOKIE, '', ['expires' => time() - 3600, 'path' => '/', 'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off', 'httponly' => true, 'samesite' => 'Lax']);
        Response::json(['ok' => true]);
    }

    public function apiTheme(): void
    {
        $userId = Auth::userId();
        $theme  = Request::input('theme', 'light');

        if (!in_array($theme, User::THEMES, true)) {
            Response::json(['error' => 'ธีมไม่ถูกต้อง'], 422);
        }

        User::updateTheme($userId, $theme);
        Response::json(['ok' => true, 'theme' => $theme]);
    }

    public function apiDayColor(): void
    {
        $userId = Auth::userId();
        $on     = Request::input('enabled', null);

        if (!is_bool($on) && !in_array($on, [0, 1, '0', '1'], true)) {
            Response::json(['error' => 'ค่าไม่ถูกต้อง'], 422);
        }

        User::updateDayColor($userId, (bool)(int)$on);
        Response::json(['ok' => true, 'day_color' => (bool)(int)$on]);
    }

    /** The pastel the page sits on: one of User::DESKS. */
    public function apiDesk(): void
    {
        $desk = Request::input('desk', null);
        if (!is_string($desk) || !isset(User::DESKS[$desk])) {
            Response::json(['error' => 'เลือกสีโต๊ะจากที่มีให้เท่านั้น'], 422);
        }

        User::updateDesk(Auth::userId(), $desk);
        Response::json(['ok' => true, 'desk' => $desk]);
    }

    /**
     * บันทึกค่าเริ่มของวันแจ้งเตือนล่วงหน้า (REQ-6)
     *
     * รับได้ทั้ง array และ CSV ของแต่ละชุด แล้ว normalize ให้เหลือเฉพาะ 0/1/3/7
     * ค่าว่างคือไม่แจ้งเตือนเป็นค่าเริ่ม คืนค่า CSV ที่บันทึกจริงเพื่อให้หน้าเว็บใช้ต่อ
     */
    public function apiReminderDefaults(): void
    {
        $userId = Auth::userId();
        $event  = ReminderDays::normalize(Request::list('event_remind_default') ?? Request::input('event_remind_default', ''));
        $sub    = ReminderDays::normalize(Request::list('subscription_remind_default') ?? Request::input('subscription_remind_default', ''));

        User::updateReminderDefaults($userId, $event, $sub);

        Response::json([
            'ok'                          => true,
            'event_remind_default'        => $event,
            'subscription_remind_default' => $sub,
        ]);
    }

    public function apiTimezone(): void
    {
        $userId = Auth::userId();
        $tz     = Request::input('timezone', '');

        // Validate against PHP's timezone list
        if (!$tz || !in_array($tz, timezone_identifiers_list(), true)) {
            Response::json(['error' => 'เขตเวลาไม่ถูกต้อง'], 422);
        }

        User::updateTimezone($userId, $tz);
        Response::json(['ok' => true, 'timezone' => $tz]);
    }

    public function apiMenus(): void
    {
        $userId = Auth::userId();
        $menus  = Request::input('menus', []);
        $order  = Request::input('order', []);
        $tabs   = Request::list('mobile_tabs');

        if (!is_array($menus) || !is_array($order)) {
            Response::json(['error' => 'รูปแบบข้อมูลไม่ถูกต้อง'], 422);
        }

        $allowedMenus = AppMenus::KEYS;
        $menus = array_map('strval', $menus);
        $order = array_map('strval', $order);
        $hiddenMenus = [];
        foreach ($allowedMenus as $m) {
            if (!in_array($m, $menus)) {
                $hiddenMenus[] = $m;
            }
        }

        $normalizedOrder = AppMenus::ordered($order);

        // The two places in the phone's bottom bar: two different menus that are
        // also shown. Left out of the request, the saved choice stays as it is.
        $tabsJson = null;
        if ($tabs !== null) {
            $tabs = array_values(array_map('strval', $tabs));
            $valid = count($tabs) === 2 && $tabs[0] !== $tabs[1]
                && !array_diff($tabs, AppMenus::KEYS) && !array_diff($tabs, $menus);
            if (!$valid) {
                Response::json(['error' => 'เลือกเมนูในแถบล่างให้ครบสองช่อง ต้องเป็นเมนูที่ต่างกันและยังแสดงอยู่'], 422);
            }
            $tabsJson = json_encode($tabs);
        }

        // ชื่อหมวดและหมวดของเมนู (REQ-9, REQ-10) ไม่ส่งมาคือคงค่าเดิม ส่ง {} คือกลับค่าตั้งต้น
        // ชื่อที่ยาวเกินทำให้ทั้งคำขอไม่ถูกบันทึก ผู้ใช้จะได้ไม่เสียการติ๊กกับลำดับครึ่งเดียว (EDGE-4)
        // ใช้ list() ไม่ใช่ input(): input() ที่ default ไม่ใช่ array ทิ้งค่าที่เป็น object ไปเงียบ ๆ
        $layoutInput = Request::list('layout');
        $layout = null;
        if ($layoutInput !== null) {
            $problem = AppMenus::nameError($layoutInput['names'] ?? []);
            if ($problem !== null) {
                Response::json(['error' => $problem], 422);
            }
            $layout = AppMenus::layout($layoutInput);
        }

        $json = json_encode($hiddenMenus);
        $orderJson = json_encode($normalizedOrder);
        $db = DB::conn();
        try {
            $db->beginTransaction();
            User::updateHiddenMenus($userId, $json);
            User::updateMenuOrder($userId, $orderJson);
            if ($tabsJson !== null) User::updateMobileTabs($userId, $tabsJson);
            if ($layout !== null) {
                User::updateMenuLayout($userId, $layout === AppMenus::NO_LAYOUT ? null : json_encode($layout, JSON_UNESCAPED_UNICODE));
            }
            $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            Response::json(['error' => 'บันทึกการตั้งค่าเมนูไม่สำเร็จ กรุณาลองใหม่อีกครั้ง'], 500);
        }

        Response::json(['ok' => true, 'hidden_menus' => $hiddenMenus, 'menu_order' => $normalizedOrder, 'menu_layout' => $layout]);
    }

    /**
     * บันทึก Bot Token, Chat ID และสวิตช์เหตุการณ์ที่ผู้ใช้เปิดรับ
     * รับเฉพาะคีย์ที่อยู่ใน TelegramService::NOTIFY_EVENTS เท่านั้น คีย์อื่นถูกทิ้ง
     */
    public function apiTelegram(): void
    {
        $userId = Auth::userId();
        $botToken = Request::input('telegram_bot_token', '');
        $chatId = Request::input('telegram_chat_id', '');

        $notifyEvents = Request::input('telegram_notify_events', []);
        if (!is_array($notifyEvents)) {
            $notifyEvents = [];
        }

        $allowed = array_flip(TelegramService::NOTIFY_EVENTS);
        $filtered = [];
        foreach ($notifyEvents as $event => $enabled) {
            if (is_string($event) && isset($allowed[$event])) {
                $filtered[$event] = (bool)$enabled;
            }
        }

        $jsonEvents = $filtered === [] ? null : json_encode($filtered);

        User::updateTelegramSettings($userId, $botToken, $chatId, $jsonEvents);
        Response::json(['ok' => true]);
    }

    public function apiTelegramTest(): void
    {
        $botToken = Request::input('telegram_bot_token', '');
        $chatId = Request::input('telegram_chat_id', '');

        if (empty($botToken)) {
            $saved = User::getSettings(Auth::userId());
            $botToken = User::decryptTelegramToken($saved['telegram_bot_token'] ?? '');
        }

        if (empty($botToken) || empty($chatId)) {
            Response::json(['error' => 'กรุณากรอก Bot Token และ Chat ID ก่อนทดสอบ'], 422);
        }

        require_once ROOT . '/core/TelegramService.php';
        $msg = TelegramService::card(
            '🤖',
            'การทดสอบระบบแจ้งเตือน',
            'DayFlow พร้อมใช้งาน',
            [['📡', 'เชื่อมต่อ Telegram Bot สำเร็จ']],
            null,
            'ส่งจากหน้าตั้งค่า'
        );
        $success = TelegramService::sendMessage($botToken, $chatId, $msg);

        if ($success) {
            Response::json(['ok' => true]);
        } else {
            Response::json(['error' => 'ส่งข้อความไม่สำเร็จ กรุณาตรวจสอบ Token และ Chat ID อีกครั้ง'], 500);
        }
    }

    public function apiCronTest(): void
    {
        Response::json(['error' => 'งานแจ้งเตือนทำงานผ่าน Docker worker เท่านั้น'], 410);
    }
}
