<?php
// =====================================================
// core/Auth.php — Authentication Gate
// =====================================================

class Auth
{
    private static ?array $cachedUser = null;
    private static bool $isShareMode = false;
    private static int $sharedUserId = 0;
    private static array $sharedMenus = [];
    private static string $shareToken = '';

    /**
     * เปิดโหมดแชร์ให้คำขอนี้ พร้อมจำโทเคนไว้ให้วิวและ JS ส่งต่อในทุกคำขอ
     * (ผู้ใช้ที่ล็อกอินอยู่ต้องพาโทเคนมาเองทุกครั้ง ไม่เก็บใน session)
     */
    public static function setShareMode(int $userId, array $menus, string $token = ''): void
    {
        self::$isShareMode = true;
        self::$sharedUserId = $userId;
        self::$sharedMenus = $menus;
        self::$shareToken = $token;
    }

    public static function isReadOnly(): bool
    {
        return self::$isShareMode;
    }

    /**
     * โทเคนของลิงก์แชร์ที่คำขอนี้กำลังดูอยู่ (ว่างเมื่อไม่ได้อยู่ในโหมดแชร์)
     * header.php ใช้ค่านี้แทนการอ่าน $_SESSION เพราะเจ้าของที่ล็อกอินอยู่
     * จะไม่เก็บโทเคนในเซสชันอีกต่อไป
     */
    public static function shareToken(): string
    {
        return self::$shareToken;
    }

    public static function getSharedMenus(): array
    {
        return self::$sharedMenus;
    }

    public static function requireLogin(): void
    {
        if (self::$isShareMode) return; // Allow access in share mode

        // บายพาสสิทธิ์ล็อกอินสำหรับผู้เยี่ยมชมผ่านลิงก์สาธารณะ (ในเส้นทางที่เกี่ยวข้องกับโครงการ)
        if (!empty($_SESSION['active_project_share_token'])) {
            $path = Request::path();
            if (strpos($path, '/projects') === 0 || strpos($path, '/api/projects') === 0) {
                return;
            }
        }

        if (empty($_SESSION['user_id'])) {
            self::restoreRemembered();
        }

        if (empty($_SESSION['user_id'])) {
            if (Request::isApi()) {
                Response::json(['error' => 'กรุณาเข้าสู่ระบบ'], 401);
            }
            Response::redirect('/login');
        }
    }

    public static function userId(): int
    {
        if (self::$isShareMode) return self::$sharedUserId;
        return (int)($_SESSION['user_id'] ?? 0);
    }

    public static function user(): ?array
    {
        if (self::$cachedUser !== null) return self::$cachedUser;
        
        $uid = self::userId();
        if (!$uid) return null;

        self::$cachedUser = DB::run(
            'SELECT id, username, email, display_name, avatar_path FROM users WHERE id = ?',
            [$uid]
        )->fetch() ?: null;
        return self::$cachedUser;
    }

    /**
     * เปิดเซสชันของผู้ใช้คนใหม่ และทิ้งคีย์ตู้เซฟ/สถานะกู้คืนของบัญชีก่อนหน้า
     * เพราะเบราว์เซอร์เดิมอาจล็อกอินสลับบัญชีโดยไม่ผ่าน logout
     */
    public static function login(array $user): void
    {
        session_regenerate_id(true);
        unset($_SESSION['safe'], $_SESSION['safe_recover']);
        $_SESSION['user_id']      = $user['id'];
        $_SESSION['display_name'] = $user['display_name'] ?: $user['username'];
        self::$cachedUser = null;
    }

    public static function logout(): void
    {
        if (class_exists('RememberToken')) RememberToken::revokeCurrent();
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $p = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000,
                $p['path'], $p['domain'], $p['secure'], $p['httponly']);
        }
        session_destroy();
        self::$cachedUser = null;
    }

    public static function restoreRemembered(): bool
    {
        if (!empty($_SESSION['user_id']) || !class_exists('RememberToken')) return !empty($_SESSION['user_id']);
        $value = $_COOKIE[RememberToken::COOKIE] ?? '';
        if ($value === '') return false;
        $user = RememberToken::consume($value);
        if (!$user) return false;
        self::login($user);
        return true;
    }

    /**
     * Whether the signed-in account is the public demo, which every visitor
     * of /demo shares. Share mode is never the demo: it acts as the owner.
     */
    public static function isDemo(): bool
    {
        static $isDemo = null;
        if ($isDemo !== null) return $isDemo;
        if (self::$isShareMode || empty($_SESSION['user_id'])) return $isDemo = false;

        return $isDemo = (bool)DB::run(
            'SELECT is_demo FROM users WHERE id = ?',
            [(int)$_SESSION['user_id']]
        )->fetchColumn();
    }

    public static function check(): bool
    {
        return self::$isShareMode || !empty($_SESSION['user_id']);
    }

    /**
     * The look the signed-in user chose: the theme, and whether today's
     * weekday colour is on. Read once per request, with SELECT * so that a
     * server whose migration has not run yet still renders (the column is
     * simply absent and the default applies).
     *
     * @return array{theme: string, day_color: bool, desk: string}
     */
    public static function appearance(): array
    {
        static $appearance = null;
        if ($appearance !== null) return $appearance;

        $appearance = ['theme' => 'light', 'day_color' => true, 'desk' => 'sage'];
        if (self::check()) {
            $row = DB::run('SELECT * FROM user_settings WHERE user_id = ?', [self::userId()])->fetch();
            if ($row) {
                $appearance['theme'] = $row['theme'] ?? 'light';
                $appearance['day_color'] = (int)($row['day_color'] ?? 1) === 1;
                // A value this build does not know (or no column yet) falls back to sage.
                $desk = (string)($row['desk'] ?? 'sage');
                $appearance['desk'] = isset(User::DESKS[$desk]) ? $desk : 'sage';
            }
        }
        return $appearance;
    }

    public static function theme(): string
    {
        return self::appearance()['theme'];
    }
}
