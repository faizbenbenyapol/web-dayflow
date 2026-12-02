<?php
// =====================================================
// core/Router.php — URL Dispatcher
// =====================================================

class Router
{
    private array $routes = [];

    public function __construct()
    {
        $this->registerRoutes();
    }

    /**
     * Register all application routes
     * Format: [METHOD, pattern, ControllerClass, method, requiresAuth]
     */
    private function registerRoutes(): void
    {
        // --- Auth ---
        $this->add('GET',  '/health',    'HealthController', 'index',       false);
        $this->add('GET',  '/login',    'AuthController', 'showLogin',  false);
        $this->add('GET',  '/register', 'AuthController', 'showLogin',  false);
        $this->add('GET',  '/demo',     'AuthController', 'demo',       false);
        $this->add('GET',  '/logout',   'AuthController', 'logout',     true);

        // --- Pages ---
        $this->add('GET', '/',              'DashboardController', 'index',   true);
        $this->add('GET', '/tasks',         'TaskController',       'index',   true);
        $this->add('GET', '/notes',         'NoteController',       'index',   true);
        $this->add('GET', '/notes/{id}',    'NoteController',       'editor',  true);
        $this->add('GET', '/share-capture', 'NoteController',       'shareCapture', true);
        $this->add('GET', '/planner',       'PlannerController',    'index',   true);
        $this->add('GET', '/projects',      'ProjectController',    'index',   true);
        $this->add('GET', '/project/shared/{token}', 'ProjectController', 'sharedProjectView', false);
        $this->add('GET', '/exercise',      'ExerciseController',   'index',   true);
        $this->add('GET', '/finance',       'FinanceController',    'index',   true);
        $this->add('GET', '/subscriptions', 'SubscriptionController','index',  true);
        $this->add('GET', '/files',         'FileController',       'index',   true);
        $this->add('GET', '/files/{id}',    'FileController',       'folder',  true);
        $this->add('GET', '/settings',      'SettingsController',   'index',   true);
        $this->add('GET', '/food-notes',    'FoodNoteController',   'index',   true);
        $this->add('GET', '/calculator',    'CalculatorController', 'index',   true);
        $this->add('GET', '/ai',            'AiController',         'index',   true);
        $this->add('GET', '/review',        'ReviewController',     'index',   true);
        $this->add('GET', '/dev/components', 'DevController',   'components', true);

        // --- API: Auth ---
        $this->add('POST', '/api/auth/login',    'AuthController', 'apiLogin',    false);
        $this->add('POST', '/api/auth/logout',   'AuthController', 'apiLogout',   true);
        $this->add('POST', '/api/auth/register', 'AuthController', 'apiRegister', false);
        $this->add('POST', '/api/auth/google',   'AuthController', 'apiGoogleLogin', false);
        $this->add('POST', '/api/auth/two-factor', 'AuthController', 'apiTwoFactor', false);

        // --- API: Two-factor setup (inside a signed-in session) ---
        $this->add('GET',    '/api/settings/two-factor',         'AccountSecurityController', 'apiTwoFactorStatus',  true);
        $this->add('POST',   '/api/settings/two-factor/begin',   'AccountSecurityController', 'apiTwoFactorBegin',   true);
        $this->add('POST',   '/api/settings/two-factor/confirm', 'AccountSecurityController', 'apiTwoFactorConfirm', true);
        $this->add('POST',   '/api/settings/two-factor/recovery','AccountSecurityController', 'apiTwoFactorRecovery',true);
        $this->add('DELETE', '/api/settings/two-factor',         'AccountSecurityController', 'apiTwoFactorDisable', true);

        // --- API: Dashboard ---
        $this->add('GET',  '/api/dashboard/summary', 'DashboardController', 'summary', true);
        $this->add('POST', '/api/dashboard/layout',  'DashboardController', 'layout',  true);
        $this->add('GET',  '/api/search',              'SearchController',    'apiSearch', true);
        $this->add('GET',  '/api/review',              'ReviewController',    'apiSummary', true);

        // --- API: Browser notifications ---
        // --- API: กระดิ่งแจ้งเตือน (ทุกเมนู) ---
        $this->add('GET',    '/api/notifications',        'NotificationController', 'apiList',   true);
        $this->add('GET',    '/api/notifications/unread', 'NotificationController', 'apiUnread', true);
        $this->add('POST',   '/api/notifications/read',   'NotificationController', 'apiRead',   true);
        $this->add('GET',    '/api/push/config',      'PushController', 'apiConfig',      true);
        $this->add('POST',   '/api/push/subscribe',   'PushController', 'apiSubscribe',   true);
        $this->add('POST',   '/api/push/unsubscribe', 'PushController', 'apiUnsubscribe', true);
        $this->add('GET',    '/api/push/pending',     'PushController', 'apiPending',     true);
        $this->add('POST',   '/api/push/test',        'PushController', 'apiTest',        true);

        // --- API: Tasks ---
        $this->add('GET',    '/api/tasks',                      'TaskController',         'apiList',    true);
        $this->add('POST',   '/api/tasks',                      'TaskController',         'apiCreate',  true);
        $this->add('PUT',    '/api/tasks/{id}',                 'TaskController',         'apiUpdate',  true);
        $this->add('DELETE', '/api/tasks/{id}',                 'TaskController',         'apiDelete',  true);
        $this->add('POST',   '/api/tasks/reorder',              'TaskController',         'apiReorder', true);
        $this->add('POST',   '/api/tasks/overdue',              'TaskController',         'apiOverdueBulk', true);

        // --- API: Task Subtasks ---
        $this->add('GET',    '/api/tasks/{id}/subtasks',        'TaskSubtaskController',  'apiList',    true);
        $this->add('POST',   '/api/tasks/{id}/subtasks',        'TaskSubtaskController',  'apiCreate',  true);
        $this->add('PUT',    '/api/tasks/subtasks/{sid}',       'TaskSubtaskController',  'apiUpdate',  true);
        $this->add('DELETE', '/api/tasks/subtasks/{sid}',       'TaskSubtaskController',  'apiDelete',  true);
        $this->add('POST',   '/api/tasks/{id}/subtasks/reorder','TaskSubtaskController',  'apiReorder', true);

        // --- API: Notes ---
        $this->add('GET',    '/api/notes',                       'NoteController', 'apiList',         true);
        $this->add('POST',   '/api/notes',                       'NoteController', 'apiCreate',       true);
        $this->add('POST',   '/api/notes/quick',                 'NoteController', 'apiQuickCreate',  true);
        $this->add('GET',    '/api/notes/by-task/{tid}',         'NoteController', 'apiNotesByTask',  true);
        $this->add('GET',    '/api/notes/{id}/links',            'NoteController', 'apiLinks',        true);
        $this->add('POST',   '/api/notes/{id}/tasks',            'NoteController', 'apiTaskLinkCreate', true);
        $this->add('DELETE', '/api/notes/{id}/tasks/{tid}',      'NoteController', 'apiTaskLinkDelete', true);
        $this->add('PUT',    '/api/notes/{id}',                  'NoteController', 'apiUpdate',       true);
        $this->add('DELETE', '/api/notes/{id}',                  'NoteController', 'apiDelete',       true);
        $this->add('POST',   '/api/notes/{id}/verify',           'NoteController', 'apiVerify',       true);
        $this->add('GET',    '/api/notes/tags',                  'NoteController', 'apiTags',         true);
        $this->add('POST',   '/api/notes/tags',                  'NoteController', 'apiTagCreate',    true);
        $this->add('PUT',    '/api/notes/tags/{id}',             'NoteController', 'apiTagUpdate',    true);
        $this->add('DELETE', '/api/notes/tags/{id}',             'NoteController', 'apiTagDelete',    true);
        $this->add('GET',    '/api/notes/{id}/blocks',           'NoteController', 'apiBlocksList',   true);
        $this->add('POST',   '/api/notes/{id}/blocks',           'NoteController', 'apiBlockCreate',  true);
        $this->add('PUT',    '/api/notes/{id}/blocks/{bid}',     'NoteController', 'apiBlockUpdate',  true);
        $this->add('DELETE', '/api/notes/{id}/blocks/{bid}',     'NoteController', 'apiBlockDelete',  true);
        $this->add('POST',   '/api/notes/{id}/blocks/reorder',   'NoteController', 'apiBlockReorder', true);

        // --- API: Planner ---
        $this->add('GET',    '/api/planner/events',      'PlannerController', 'apiEventsList',   true);
        $this->add('POST',   '/api/planner/events',      'PlannerController', 'apiEventCreate',  true);
        $this->add('PUT',    '/api/planner/events/{id}', 'PlannerController', 'apiEventUpdate',  true);
        $this->add('DELETE', '/api/planner/events/{id}', 'PlannerController', 'apiEventDelete',  true);
        $this->add('GET',    '/api/planner/events/export.ics', 'PlannerController', 'apiEventsExport', true);
        $this->add('POST',   '/api/planner/events/import',     'PlannerController', 'apiEventsImport', true);
        $this->add('GET',    '/api/planner/todos',       'PlannerController', 'apiTodosList',    true);
        $this->add('POST',   '/api/planner/todos',       'PlannerController', 'apiTodoCreate',   true);
        $this->add('PUT',    '/api/planner/todos/{id}',  'PlannerController', 'apiTodoUpdate',   true);
        $this->add('DELETE', '/api/planner/todos/{id}',  'PlannerController', 'apiTodoDelete',   true);
        $this->add('POST',   '/api/planner/todos/reorder','PlannerController','apiTodoReorder',  true);

        // --- API: Exercise ---
        $this->add('GET',    '/api/exercise',                 'ExerciseController', 'apiList',           true);
        $this->add('POST',   '/api/exercise',                 'ExerciseController', 'apiCreate',         true);
        $this->add('PUT',    '/api/exercise/{id}',            'ExerciseController', 'apiUpdate',         true);
        $this->add('DELETE', '/api/exercise/{id}',            'ExerciseController', 'apiDelete',         true);
        $this->add('GET',    '/api/exercise/stats',           'ExerciseController', 'apiStats',          true);
        $this->add('GET',    '/api/exercise/categories',      'ExerciseController', 'apiCategoriesList',   true);
        $this->add('POST',   '/api/exercise/categories',      'ExerciseController', 'apiCategoryCreate',   true);
        $this->add('PUT',    '/api/exercise/categories/{id}', 'ExerciseController', 'apiCategoryUpdate',   true);
        $this->add('DELETE', '/api/exercise/categories/{id}', 'ExerciseController', 'apiCategoryDelete',   true);

        // --- API: Finance ---
        $this->add('GET',    '/api/finance',                  'FinanceController', 'apiList',           true);
        $this->add('POST',   '/api/finance',                  'FinanceController', 'apiCreate',         true);
        $this->add('PUT',    '/api/finance/{id}',             'FinanceController', 'apiUpdate',         true);
        $this->add('DELETE', '/api/finance/{id}',             'FinanceController', 'apiDelete',         true);
        $this->add('GET',    '/api/finance/summary',          'FinanceController', 'apiSummary',        true);
        $this->add('GET',    '/api/finance/chart',            'FinanceController', 'apiChart',          true);
        $this->add('GET',    '/api/finance/categories',       'FinanceController', 'apiCategoriesList', true);
        $this->add('POST',   '/api/finance/categories',       'FinanceController', 'apiCategoryCreate', true);
        $this->add('PUT',    '/api/finance/categories/{id}',  'FinanceController', 'apiCategoryUpdate', true);
        $this->add('DELETE', '/api/finance/categories/{id}',  'FinanceController', 'apiCategoryDelete', true);

        // --- API: Subscriptions ---
        $this->add('GET',    '/api/subscriptions',            'SubscriptionController', 'apiList',   true);
        $this->add('POST',   '/api/subscriptions',            'SubscriptionController', 'apiCreate', true);
        $this->add('PUT',    '/api/subscriptions/{id}',       'SubscriptionController', 'apiUpdate', true);
        $this->add('DELETE', '/api/subscriptions/{id}',       'SubscriptionController', 'apiDelete', true);
        $this->add('POST',   '/api/subscriptions/{id}/renew', 'SubscriptionController', 'apiRenew',  true);

        // --- API: Files ---
        $this->add('GET',    '/api/files',                  'FileController', 'apiList',        true);
        $this->add('POST',   '/api/files/folder',           'FileController', 'apiFolder',      true);
        $this->add('POST',   '/api/files/upload',           'FileController', 'apiUpload',      true);
        $this->add('PUT',    '/api/files/{id}/rename',      'FileController', 'apiRename',      true);
        $this->add('PUT',    '/api/files/{id}/move',        'FileController', 'apiMove',        true);
        $this->add('DELETE', '/api/files/{id}',             'FileController', 'apiDelete',      true);
        $this->add('GET',    '/api/files/{id}/download',    'FileController', 'apiDownload',    true);
        $this->add('GET',    '/api/files/folders',          'FileController', 'apiFoldersList', true);

        // --- Share Links (public, no auth) ---
        $this->add('GET', '/share/{token}',                     'ShareController', 'viewShare',      false);
        $this->add('GET', '/share/{token}/download/{fileId}',   'ShareController', 'publicDownload', false);
        $this->add('GET', '/share/{token}/image/{fileId}',      'ShareController', 'publicImage',    false);

        // --- API: Share Links (auth) ---
        $this->add('GET',    '/api/shares',      'ShareController', 'apiList',   true);
        $this->add('POST',   '/api/shares',      'ShareController', 'apiCreate', true);
        $this->add('PUT',    '/api/shares/{id}', 'ShareController', 'apiUpdate', true);
        $this->add('DELETE', '/api/shares/{id}', 'ShareController', 'apiDelete', true);

        // --- App Shares (Modules) ---
        $this->add('GET', '/shared/{token}',                     'AppShareController', 'viewShared', false);
        $this->add('GET', '/shared/{token}/manifest.webmanifest', 'AppShareController', 'manifest',  false);
        $this->add('GET', '/exit-share',                         'AppShareController', 'exitShare',  false);
        $this->add('GET',    '/api/app-shares',                  'AppShareController', 'apiList',    true);
        $this->add('POST',   '/api/app-shares',                  'AppShareController', 'apiCreate',  true);
        $this->add('DELETE', '/api/app-shares/{id}',             'AppShareController', 'apiDelete',  true);

        // --- Page: File Tools ---
        $this->add('GET',  '/file-tools',                    'FileToolsController', 'index',        true);

        // --- API: File Tools ---
        $this->add('POST', '/api/file-tools/image',          'FileToolsController', 'apiImage',     true);
        $this->add('POST', '/api/file-tools/zip/create',     'FileToolsController', 'apiZipCreate', true);
        $this->add('POST', '/api/file-tools/zip/inspect',    'FileToolsController', 'apiZipInspect',true);
        $this->add('POST', '/api/file-tools/zip/extract',    'FileToolsController', 'apiZipExtract',true);

        // --- Page: Safe (per-account vault) ---
        $this->add('GET',    '/safe',                        'SafeController', 'index',          true);

        // --- Page & API: File Transfer ---
        $this->add('GET',    '/transfer',                    'FileTransferController', 'index',      true);
        $this->add('POST',   '/api/transfer/start',          'FileTransferController', 'apiStart',   true);
        $this->add('POST',   '/api/transfer/{id}/chunk',     'FileTransferController', 'apiChunk',   true);
        $this->add('POST',   '/api/transfer/{id}/finish',    'FileTransferController', 'apiFinish',  true);
        $this->add('GET',    '/api/transfer',                'FileTransferController', 'apiList',    true);
        $this->add('DELETE', '/api/transfer/{id}',           'FileTransferController', 'apiDelete',  true);
        $this->add('POST',   '/api/transfer/receive',        'FileTransferController', 'apiReceive', false);
        $this->add('GET',    '/transfer/receive',            'FileTransferController', 'receivePage', false);
        $this->add('GET',    '/transfer/download/{token}',   'FileTransferController', 'download',   false);
        $this->add('GET',    '/transfer/download/{token}/{part}', 'FileTransferController', 'downloadPart', false);

        // --- API: Food Notes ---
        $this->add('GET',    '/api/food-notes',      'FoodNoteController', 'apiList',   true);
        $this->add('POST',   '/api/food-notes',      'FoodNoteController', 'apiCreate', true);
        $this->add('PUT',    '/api/food-notes/{id}', 'FoodNoteController', 'apiUpdate', true);
        $this->add('DELETE', '/api/food-notes/{id}', 'FoodNoteController', 'apiDelete', true);

        // --- API: Settings ---
        $this->add('GET',  '/api/settings',          'SettingsController', 'apiGet',      true);
        $this->add('GET',  '/api/settings/devices',  'AccountSecurityController', 'apiDevices',  true);
        $this->add('DELETE', '/api/settings/devices/{id}', 'AccountSecurityController', 'apiDeviceRevoke', true);
        $this->add('POST', '/api/settings/devices/revoke-others', 'AccountSecurityController', 'apiDevicesRevokeOthers', true);
        $this->add('POST', '/api/settings/profile',  'SettingsController', 'apiProfile',  true);
        $this->add('POST', '/api/settings/password', 'SettingsController', 'apiPassword', true);
        $this->add('POST', '/api/settings/theme',    'SettingsController', 'apiTheme',    true);
        $this->add('POST', '/api/settings/day-color', 'SettingsController', 'apiDayColor', true);
        $this->add('POST', '/api/settings/desk',      'SettingsController', 'apiDesk', true);
        $this->add('POST', '/api/settings/timezone', 'SettingsController', 'apiTimezone', true);
        $this->add('POST', '/api/settings/reminder-defaults', 'SettingsController', 'apiReminderDefaults', true);
        $this->add('POST', '/api/settings/menus',    'SettingsController', 'apiMenus',    true);
        $this->add('POST', '/api/settings/telegram', 'SettingsController', 'apiTelegram', true);
        $this->add('POST', '/api/settings/telegram/test', 'SettingsController', 'apiTelegramTest', true);
        $this->add('POST', '/api/settings/telegram/cron', 'SettingsController', 'apiCronTest', true);
        $this->add('GET',  '/api/settings/export',   'AccountDataController', 'apiExport',   true);
        $this->add('POST', '/api/settings/import',   'AccountDataController', 'apiImport',   true);
        $this->add('POST', '/api/settings/delete',   'AccountDataController', 'apiDeleteAccount', true);

        // --- API: Safe (per-account vault) ---
        $this->add('GET',    '/api/safe/status',                    'SafeController', 'apiStatus',       true);
        $this->add('POST',   '/api/safe/setup',                     'SafeController', 'apiSetup',        true);
        $this->add('POST',   '/api/safe/unlock',                    'SafeController', 'apiUnlock',       true);
        $this->add('POST',   '/api/safe/lock',                      'SafeController', 'apiLock',         true);
        $this->add('POST',   '/api/safe/recover/check',             'SafeController', 'apiRecoverCheck', true);
        $this->add('POST',   '/api/safe/recover/pin',               'SafeController', 'apiRecoverPin',   true);
        $this->add('POST',   '/api/safe/reset',                     'SafeController', 'apiReset',        true);
        $this->add('GET',    '/api/safe/items',                     'SafeController', 'apiItems',        true);
        $this->add('GET',    '/api/safe/items/{id}/secret',         'SafeController', 'apiItemSecret',   true);
        $this->add('POST',   '/api/safe/items',                     'SafeController', 'apiItemCreate',   true);
        $this->add('PUT',    '/api/safe/items/{id}',                'SafeController', 'apiItemUpdate',   true);
        $this->add('DELETE', '/api/safe/items/{id}',                'SafeController', 'apiItemDelete',   true);

        // --- API: AI ---
        $this->add('GET',    '/api/ai/keys',                  'AiController', 'apiKeysList',       true);
        $this->add('POST',   '/api/ai/keys',                  'AiController', 'apiKeysSave',       true);
        $this->add('POST',   '/api/ai/keys/test',             'AiController', 'apiKeysTest',       true);
        $this->add('DELETE', '/api/ai/keys/{provider}',       'AiController', 'apiKeysDelete',     true);
        $this->add('POST',   '/api/ai/script',                'AiController', 'apiGenerateScript', true);
        $this->add('POST',   '/api/ai/regenerate',            'AiController', 'apiRegenerateSection', true);
        $this->add('POST',   '/api/ai/video',                 'AiController', 'apiGenerateVideo',  true);
        $this->add('GET',    '/api/ai/video/{id}/status',     'AiController', 'apiVideoStatus',    true);
        $this->add('GET',    '/api/ai/history',               'AiController', 'apiHistory',        true);
        $this->add('DELETE', '/api/ai/history/{id}',          'AiController', 'apiHistoryDelete',  true);
        $this->add('POST',   '/api/ai/chat',                  'AiChatController', 'chat',          true);
        $this->add('POST',   '/api/ai/chat/confirm',          'AiChatController', 'confirm',       true);

        // --- Page & API: Skills (Time Tracker) ---
        $this->add('GET',    '/skills',                       'SkillController', 'index',          true);
        $this->add('GET',    '/api/skills',                   'SkillController', 'apiList',        true);
        $this->add('POST',   '/api/skills',                   'SkillController', 'apiCreate',      true);
        $this->add('PUT',    '/api/skills/{id}',              'SkillController', 'apiUpdate',      true);
        $this->add('DELETE', '/api/skills/{id}',              'SkillController', 'apiDelete',      true);
        $this->add('GET',    '/api/skills/logs',              'SkillController', 'apiLogsList',    true);
        $this->add('GET',    '/api/skills/stats',             'SkillController', 'apiStats',       true);
        $this->add('POST',   '/api/skills/timer/start',       'SkillController', 'apiStartTimer',  true);
        $this->add('POST',   '/api/skills/timer/stop',        'SkillController', 'apiStopTimer',   true);
        $this->add('POST',   '/api/skills/timer/update',      'SkillController', 'apiUpdateTimer', true);
        $this->add('DELETE', '/api/skills/logs/{id}',         'SkillController', 'apiDeleteLog',   true);

        // --- Page & API: Pomodoro Focus ---
        $this->add('GET',    '/focus',                        'FocusController', 'index',          true);
        $this->add('GET',    '/habits',                       'HabitController', 'index',          true);
        $this->add('GET',    '/quick-notes',                  'QuickController', 'index',          true);
        $this->add('GET',    '/bookmarks',                    'BookmarkController', 'index',        true);
        $this->add('GET',    '/api/focus',                    'FocusController', 'apiList',        true);
        $this->add('POST',   '/api/focus',                    'FocusController', 'apiCreate',      true);
        $this->add('DELETE', '/api/focus/{id}',              'FocusController', 'apiDelete',      true);
        $this->add('GET',    '/api/habits',                  'HabitController', 'apiList',        true);
        $this->add('POST',   '/api/habits',                  'HabitController', 'apiCreate',      true);
        $this->add('PUT',    '/api/habits/{id}',             'HabitController', 'apiUpdate',      true);
        $this->add('POST',   '/api/habits/{id}/toggle',      'HabitController', 'apiToggle',      true);
        $this->add('DELETE', '/api/habits/{id}',              'HabitController', 'apiDelete',      true);
        $this->add('GET',    '/api/bookmarks',                'BookmarkController', 'apiList',     true);
        $this->add('POST',   '/api/bookmarks',                'BookmarkController', 'apiCreate',   true);
        $this->add('DELETE', '/api/bookmarks/{id}',            'BookmarkController', 'apiDelete',  true);

        // --- Page: Stocks ---
        $this->add('GET',    '/stocks',                       'StocksController', 'index',         true);

        // --- API: Stocks transactions ---
        $this->add('GET',    '/api/stocks',                   'StocksController', 'apiList',       true);
        $this->add('POST',   '/api/stocks',                   'StocksController', 'apiCreate',     true);
        $this->add('PUT',    '/api/stocks/{id}',              'StocksController', 'apiUpdate',     true);
        $this->add('DELETE', '/api/stocks/{id}',              'StocksController', 'apiDelete',     true);

        // --- API: Stocks portfolio & pricing ---
        $this->add('GET',    '/api/stocks/summary',           'StocksController', 'apiSummary',    true);
        $this->add('GET',    '/api/stocks/chart',             'StocksController', 'apiChart',      true);
        $this->add('POST',   '/api/stocks/refresh',           'StocksController', 'apiRefresh',    true);
        $this->add('POST',   '/api/stocks/analyze',           'StocksController', 'apiAnalyze',    true);
        $this->add('GET',    '/api/stocks/news',              'StockFeedController', 'apiNews',    true);
        $this->add('GET',    '/api/stocks/filings',           'StockFeedController', 'apiFilings', true);
        $this->add('GET',    '/api/stocks/economy',           'StockFeedController', 'apiEconomy', true);
        $this->add('GET',    '/api/stocks/watchlists',        'StockWatchlistController', 'apiList', true);
        $this->add('POST',   '/api/stocks/watchlists/toggle', 'StockWatchlistController', 'apiToggle', true);

        // --- API: Stocks Capital & Screenshots ---
        $this->add('GET',    '/api/stocks/capital',           'StockCapitalController', 'apiList',   true);
        $this->add('POST',   '/api/stocks/capital',           'StockCapitalController', 'apiCreate', true);
        $this->add('PUT',    '/api/stocks/capital/{id}',      'StockCapitalController', 'apiUpdate', true);
        $this->add('DELETE', '/api/stocks/capital/{id}',      'StockCapitalController', 'apiDelete', true);
        $this->add('GET',    '/api/stocks/screenshots',       'StockScreenshotController', 'apiList', true);
        $this->add('GET',    '/api/stocks/screenshots/{id}/image', 'StockScreenshotController', 'apiImage', true);
        $this->add('POST',   '/api/stocks/screenshots',       'StockScreenshotController', 'apiUpload', true);
        $this->add('DELETE', '/api/stocks/screenshots/{id}',   'StockScreenshotController', 'apiDelete', true);

        // --- API: Stocks API keys ---
        $this->add('GET',    '/api/stocks/keys',              'StockKeyController', 'apiList',   true);
        $this->add('POST',   '/api/stocks/keys',              'StockKeyController', 'apiSave',   true);
        $this->add('POST',   '/api/stocks/keys/test',         'StockKeyController', 'apiTest',   true);
        $this->add('DELETE', '/api/stocks/keys/{provider}',   'StockKeyController', 'apiDelete', true);

        // --- API: Projects & Kanban ---
        $this->add('GET',    '/api/projects',              'ProjectController', 'apiList',        true);
        $this->add('POST',   '/api/projects',              'ProjectController', 'apiCreate',      true);
        $this->add('PUT',    '/api/projects/{id}',         'ProjectController', 'apiUpdate',      true);
        $this->add('DELETE', '/api/projects/{id}',         'ProjectController', 'apiDelete',      true);
        $this->add('GET',    '/api/projects/{id}/tasks',   'ProjectTaskController', 'apiTasksList',   true);
        $this->add('POST',   '/api/projects/{id}/tasks',   'ProjectTaskController', 'apiTaskCreate',  true);
        $this->add('PUT',    '/api/projects/tasks/{tid}',  'ProjectTaskController', 'apiTaskUpdate',  true);
        $this->add('DELETE', '/api/projects/tasks/{tid}',  'ProjectTaskController', 'apiTaskDelete',  true);
        $this->add('GET',    '/api/projects/tasks/{tid}/history', 'ProjectTaskController', 'apiTaskHistory', true);
        $this->add('POST',   '/api/projects/tasks/{tid}/blocks',  'ProjectTaskController', 'apiBlockCreate', true);
        $this->add('DELETE', '/api/projects/tasks/{tid}/blocks/{oid}', 'ProjectTaskController', 'apiBlockDelete', true);
        $this->add('POST',   '/api/projects/tasks/{tid}/links',   'ProjectTaskController', 'apiLinkCreate',  true);
        $this->add('DELETE', '/api/projects/tasks/{tid}/links/{lid}', 'ProjectTaskController', 'apiLinkDelete', true);
        $this->add('POST',   '/api/projects/{id}/components',     'ProjectComponentController', 'apiCreate', true);
        $this->add('PUT',    '/api/projects/components/{cid}',    'ProjectComponentController', 'apiUpdate', true);
        $this->add('DELETE', '/api/projects/components/{cid}',    'ProjectComponentController', 'apiDelete', true);
        // การตลาด (P2): ช่องทาง แคมเปญ และสถานะอนุมัติของโพสต์
        $this->add('POST',   '/api/projects/{id}/channels',       'ProjectChannelController', 'apiCreate', true);
        $this->add('PUT',    '/api/projects/channels/{cid}',      'ProjectChannelController', 'apiUpdate', true);
        $this->add('DELETE', '/api/projects/channels/{cid}',      'ProjectChannelController', 'apiDelete', true);
        $this->add('POST',   '/api/projects/{id}/campaigns',      'ProjectCampaignController', 'apiCreate', true);
        $this->add('PUT',    '/api/projects/campaigns/{cid}',     'ProjectCampaignController', 'apiUpdate', true);
        $this->add('DELETE', '/api/projects/campaigns/{cid}',     'ProjectCampaignController', 'apiDelete', true);
        $this->add('POST',   '/api/projects/tasks/{tid}/approval', 'ProjectTaskController', 'apiApproval', true);
        // บัญชี (P3): งบ ค่าใช้จ่าย ใบเสร็จ สมุดรายชื่อ เอกสารขาย การรับเงิน ผู้ออกเอกสาร หน้าพิมพ์
        $this->add('GET',    '/api/projects/{id}/finance',              'ProjectFinanceController', 'apiSummary', true);
        $this->add('POST',   '/api/projects/{id}/budgets',              'ProjectFinanceController', 'apiBudgetCreate', true);
        $this->add('PUT',    '/api/projects/budgets/{bid}',             'ProjectFinanceController', 'apiBudgetUpdate', true);
        $this->add('DELETE', '/api/projects/budgets/{bid}',             'ProjectFinanceController', 'apiBudgetDelete', true);
        $this->add('POST',   '/api/projects/{id}/expenses',             'ProjectFinanceController', 'apiExpenseCreate', true);
        $this->add('PUT',    '/api/projects/expenses/{eid}',            'ProjectFinanceController', 'apiExpenseUpdate', true);
        $this->add('DELETE', '/api/projects/expenses/{eid}',            'ProjectFinanceController', 'apiExpenseDelete', true);
        $this->add('POST',   '/api/projects/expenses/{eid}/state',      'ProjectFinanceController', 'apiExpenseState', true);
        $this->add('POST',   '/api/projects/expenses/{eid}/receipts',   'ProjectFinanceController', 'apiReceiptUpload', true);
        $this->add('GET',    '/api/projects/expenses/{eid}/receipts/{fid}', 'ProjectFinanceController', 'apiReceiptDownload', true);
        $this->add('DELETE', '/api/projects/expenses/{eid}/receipts/{fid}', 'ProjectFinanceController', 'apiReceiptDelete', true);
        $this->add('POST',   '/api/projects/{id}/contacts',             'ProjectFinanceController', 'apiContactCreate', true);
        $this->add('PUT',    '/api/projects/contacts/{cid}',            'ProjectFinanceController', 'apiContactUpdate', true);
        $this->add('DELETE', '/api/projects/contacts/{cid}',            'ProjectFinanceController', 'apiContactDelete', true);
        $this->add('POST',   '/api/projects/{id}/documents',            'ProjectFinanceController', 'apiDocumentCreate', true);
        $this->add('PUT',    '/api/projects/documents/{did}',           'ProjectFinanceController', 'apiDocumentUpdate', true);
        $this->add('DELETE', '/api/projects/documents/{did}',           'ProjectFinanceController', 'apiDocumentDelete', true);
        $this->add('POST',   '/api/projects/documents/{did}/issue',     'ProjectFinanceController', 'apiDocumentIssue', true);
        $this->add('POST',   '/api/projects/documents/{did}/sent',      'ProjectFinanceController', 'apiDocumentSent', true);
        $this->add('POST',   '/api/projects/documents/{did}/cancel',    'ProjectFinanceController', 'apiDocumentCancel', true);
        $this->add('POST',   '/api/projects/documents/{did}/convert',   'ProjectFinanceController', 'apiDocumentConvert', true);
        $this->add('POST',   '/api/projects/documents/{did}/payments',  'ProjectFinanceController', 'apiPaymentCreate', true);
        $this->add('DELETE', '/api/projects/documents/{did}/payments/{pid}', 'ProjectFinanceController', 'apiPaymentDelete', true);
        $this->add('PUT',    '/api/projects/{id}/issuer',               'ProjectFinanceController', 'apiIssuerUpdate', true);
        $this->add('POST',   '/api/projects/{id}/logo',                 'ProjectFinanceController', 'apiLogoUpload', true);
        $this->add('GET',    '/api/projects/{id}/logo',                 'ProjectFinanceController', 'apiLogoDownload', true);
        $this->add('GET',    '/projects/print/{did}',                   'ProjectFinanceController', 'printView', true);
        $this->add('GET',    '/api/projects/tasks/{tid}/comments', 'ProjectCommentController', 'apiList',   true);
        $this->add('POST',   '/api/projects/tasks/{tid}/comments', 'ProjectCommentController', 'apiCreate', true);
        $this->add('DELETE', '/api/projects/comments/{cid}',       'ProjectCommentController', 'apiDelete', true);
        $this->add('GET',    '/api/projects/tasks/{tid}/files',       'ProjectAttachmentController', 'apiList',     true);
        $this->add('POST',   '/api/projects/tasks/{tid}/files',       'ProjectAttachmentController', 'apiUpload',   true);
        $this->add('POST',   '/api/projects/tasks/{tid}/files/link',  'ProjectAttachmentController', 'apiLink',     true);
        $this->add('GET',    '/api/projects/tasks/{tid}/files/{fid}', 'ProjectAttachmentController', 'apiDownload', true);
        $this->add('DELETE', '/api/projects/tasks/{tid}/files/{fid}', 'ProjectAttachmentController', 'apiUnlink',   true);
        $this->add('POST',   '/api/projects/tasks/reorder','ProjectTaskController', 'apiTaskReorder', true);

        // --- API: Projects Sprints & Backlog Planning ---
        $this->add('GET',    '/api/projects/{id}/sprints',              'ProjectSprintController', 'apiList',   true);
        $this->add('POST',   '/api/projects/{id}/sprints',              'ProjectSprintController', 'apiCreate', true);
        $this->add('PUT',    '/api/projects/sprints/{sid}',             'ProjectSprintController', 'apiUpdate', true);
        $this->add('DELETE', '/api/projects/sprints/{sid}',             'ProjectSprintController', 'apiDelete', true);
        $this->add('POST',   '/api/projects/sprints/{sid}/start',       'ProjectSprintController', 'apiStart',  true);
        $this->add('POST',   '/api/projects/sprints/{sid}/close',       'ProjectSprintController', 'apiClose',  true);
        $this->add('GET',    '/api/projects/{id}/releases',             'ProjectReleaseController', 'apiList',    true);
        $this->add('POST',   '/api/projects/{id}/releases',             'ProjectReleaseController', 'apiCreate',  true);
        $this->add('PUT',    '/api/projects/releases/{rid}',            'ProjectReleaseController', 'apiUpdate',  true);
        $this->add('DELETE', '/api/projects/releases/{rid}',            'ProjectReleaseController', 'apiDelete',  true);
        $this->add('POST',   '/api/projects/releases/{rid}/release',    'ProjectReleaseController', 'apiRelease', true);
        $this->add('POST',   '/api/projects/{id}/plan',                 'ProjectSprintController', 'apiPlan',   true);
        $this->add('GET',    '/api/projects/{id}/reports',              'ProjectSprintController', 'apiReports', true);

        // --- API: Projects Board Columns ---
        $this->add('POST',   '/api/projects/{id}/columns',         'ProjectColumnController', 'apiCreate',  true);
        $this->add('POST',   '/api/projects/{id}/columns/reorder', 'ProjectColumnController', 'apiReorder', true);
        $this->add('PUT',    '/api/projects/columns/{cid}',        'ProjectColumnController', 'apiUpdate',  true);
        $this->add('DELETE', '/api/projects/columns/{cid}',        'ProjectColumnController', 'apiDelete',  true);

        // --- API: Projects custom fields (REQ-P6) ---
        $this->add('POST',   '/api/projects/{id}/fields',          'ProjectFieldController', 'apiCreate',  true);
        $this->add('POST',   '/api/projects/{id}/fields/reorder',  'ProjectFieldController', 'apiReorder', true);
        $this->add('PUT',    '/api/projects/fields/{fid}',         'ProjectFieldController', 'apiUpdate',  true);
        $this->add('DELETE', '/api/projects/fields/{fid}',         'ProjectFieldController', 'apiDelete',  true);

        // --- API: Projects Collaboration & Chat ---
        $this->add('GET',    '/api/projects/{id}/members',      'ProjectTeamController', 'apiMemberList',   true);
        $this->add('POST',   '/api/projects/{id}/members',      'ProjectTeamController', 'apiMemberAdd',    true);
        $this->add('PUT',    '/api/projects/{id}/members/{mid}', 'ProjectTeamController', 'apiMemberRole',   true);
        $this->add('DELETE', '/api/projects/{id}/members/{mid}', 'ProjectTeamController', 'apiMemberRemove', true);
        $this->add('GET',    '/api/projects/{id}/chat',         'ProjectTeamController', 'apiChatList',     true);
        $this->add('POST',   '/api/projects/{id}/chat',         'ProjectTeamController', 'apiChatSend',     true);
        $this->add('POST',   '/api/projects/{id}/share',        'ProjectShareController', 'apiShareEnable',  true);
        $this->add('DELETE', '/api/projects/{id}/share',        'ProjectShareController', 'apiShareDisable', true);
        $this->add('POST',   '/api/projects/guest-name',        'ProjectShareController', 'apiSetGuestName', false);
    }

    private function add(string $method, string $pattern, string $controller, string $action, bool $auth): void
    {
        $this->routes[] = [$method, $pattern, $controller, $action, $auth];
    }

    /**
     * Match URI to a route and dispatch
     */
    public function dispatch(): void
    {
        $method = Request::method();
        $path   = Request::path();

        // A shared menu URL can carry its token so mobile shortcuts and
        // browser back/forward navigation can restore read-only mode safely.
        // โทเคนอาจมาใน header X-Share-Token แทน query ได้ด้วย (apiFetch เติมให้
        // ผู้ใช้ที่ล็อกอินอยู่ ซึ่งเซสชันจะไม่จำโทเคนของลิงก์ไว้)
        require_once dirname(__DIR__) . '/models/AppShare.php';
        $rawShareToken = (string)Request::query('share', '');
        if ($rawShareToken === '') {
            $rawShareToken = trim((string)($_SERVER['HTTP_X_SHARE_TOKEN'] ?? ''));
        }
        $hasRequestShareToken = $rawShareToken !== '';
        $requestShareToken = $hasRequestShareToken && preg_match('/^[a-f0-9]{64}$/i', $rawShareToken)
            ? $rawShareToken
            : '';

        $signedIn = !empty($_SESSION['user_id']);

        // เบราว์เซอร์ที่ล็อกอินอยู่ต้องไม่รับโหมดแชร์จาก session: เปิดลิงก์ของ
        // คนอื่นแล้วกลับมาหน้าปกติ ต้องได้บัญชีของเจ้าของเครื่องคืนมา
        if ($signedIn) {
            unset($_SESSION['app_share_token']);
        }

        $activeShareToken = '';
        $activeShare = null;
        if ($hasRequestShareToken) {
            $candidate = $requestShareToken !== '' ? AppShare::getByToken($requestShareToken) : null;
            if ($candidate && AppShare::isValid($candidate)) {
                $activeShareToken = $requestShareToken;
                $activeShare = $candidate;
            } else {
                // EDGE-7: โทเคนที่คำขอนี้พามาเองแต่เปิดไม่ได้ (ผิดรูปแบบ ไม่รู้จัก
                // หรือหมดอายุ) ต้องหยุดตรงนี้ ห้ามถอยไปตอบในนามผู้ใช้ที่ล็อกอินอยู่
                // หรือบัญชีที่ session จำไว้ ไม่งั้น `?share=` ที่ตายแล้วจะกลายเป็น
                // การอ่าน/เขียนบัญชีของคนที่เปิดหน้าแชร์ค้างไว้
                // ลบ token ใน session ของแขกเฉพาะเมื่อเป็นตัวที่หมดอายุ: ค่าขยะใน URL ต้องไม่ทำให้ลิงก์ที่ยังใช้ได้หลุด
                if (!$signedIn && ($_SESSION['app_share_token'] ?? '') === $rawShareToken) unset($_SESSION['app_share_token']);
                if (Request::isApi()) {
                    Response::json(['error' => 'ลิงก์แชร์นี้หมดอายุหรือถูกลบแล้ว', 'share_expired' => true], 410);
                }
                http_response_code(410);
                $pageTitle = 'ลิงก์หมดอายุ';
                require ROOT . '/views/share/expired.php';
                exit;
            }
        } elseif (!$signedIn && !empty($_SESSION['app_share_token'])) {
            // ผู้เยี่ยมชมยังได้พฤติกรรมเดิม: โทเคนใน session เปิดลิงก์ต่อใน
            // คำขอถัดไปได้โดยไม่ต้องพา ?share= มาด้วย
            $sessionToken = (string)$_SESSION['app_share_token'];
            $candidate = AppShare::getByToken($sessionToken);
            if ($candidate && AppShare::isValid($candidate)) {
                $activeShareToken = $sessionToken;
                $activeShare = $candidate;
            }
        }

        if ($activeShare !== null) {
            // Rows written before menus were validated on save may still
            // name anything, so the stored list is filtered again here.
            $menus = AppShare::sanitizeMenus(json_decode($activeShare['menus'], true) ?: []);
            Auth::setShareMode((int)$activeShare['user_id'], $menus, $activeShareToken);
            if (!$signedIn) $_SESSION['app_share_token'] = $activeShareToken;
        } elseif (!empty($_SESSION['app_share_token'])) {
            unset($_SESSION['app_share_token']);
        }

        // Apply Read-Only restrictions. Authentication must remain available
        // so a guest can leave share mode and sign in normally.
        $isAuthTransition = in_array($path, ['/login', '/register', '/api/auth/login', '/api/auth/register', '/api/auth/google'], true);
        if (Auth::isReadOnly() && !$isAuthTransition) {
            if (!in_array($method, ['GET', 'OPTIONS'])) {
                if (Request::isApi()) Response::json(['error' => 'โหมดแชร์ดูได้เท่านั้น (Read-only)'], 403);
                Response::abort(403, 'โหมดแชร์ดูได้เท่านั้น (Read-only)');
            }

            $allowed = Auth::getSharedMenus();

            // The dashboard aggregates every module, so a share link never
            // opens it; send the visitor to the first menu it does cover.
            if ($path === '/' && $allowed !== []) {
                Response::redirect('/' . $allowed[0]);
            }

            $parts = explode('/', trim($path, '/'));
            $base = $parts[0];
            if ($base === 'api') $base = $parts[1] ?? '';

            // Only the routes needed to enter and leave share mode. Settings
            // and the dashboard must stay out: Auth::userId() is the owner's
            // here, so /api/settings/export would hand a guest the whole
            // account and /api/dashboard/summary every module's figures.
            $alwaysAllowed = ['shared', 'exit-share', 'login', 'logout'];
            if (!in_array($base, $allowed, true) && !in_array($base, $alwaysAllowed, true)) {
                if (Request::isApi()) Response::json(['error' => 'ไม่มีสิทธิ์เข้าถึงเมนูนี้'], 403);
                Response::abort(403, 'ไม่มีสิทธิ์เข้าถึงเมนูนี้');
            }
        }

        // Handle _method override for PUT/DELETE from forms
        if ($method === 'POST' && !empty($_POST['_method'])) {
            $method = strtoupper($_POST['_method']);
        }

        foreach ($this->routes as [$routeMethod, $pattern, $controller, $action, $requiresAuth]) {
            if ($routeMethod !== $method) continue;

            $params = $this->matchPattern($pattern, $path);
            if ($params === null) continue;

            // CSRF check for state-changing requests
            if (in_array($method, ['POST', 'PUT', 'DELETE', 'PATCH'])) {
                $token = Csrf::fromRequest();
                if (!Csrf::verify($token)) {
                    Response::abort(403, 'CSRF token ไม่ถูกต้อง');
                }
            }

            // Auth check
            if ($requiresAuth) {
                Auth::requireLogin();
            }

            if ($method !== 'GET' && $this->isDemoRestricted($path)) {
                Response::json(['error' => 'บัญชีทดลองใช้ไม่สามารถทำรายการนี้ได้ กรุณาสมัครสมาชิกเพื่อใช้งานเต็มรูปแบบ'], 403);
            }

            // PHP holds an exclusive lock on the session file for the whole
            // request. A page that fires several XHRs would have them queue up
            // behind each other instead of running side by side. Every session
            // write happens before this point (share token, remember-me login)
            // or in a non-GET handler, so read-only API calls can drop the lock
            // here. $_SESSION stays readable — only further writes are dropped.
            if ($method === 'GET' && Request::isApi() && session_status() === PHP_SESSION_ACTIVE) {
                session_write_close();
            }

            // Load and dispatch controller
            $controllerFile = dirname(__DIR__) . '/controllers/' . $controller . '.php';
            if (!file_exists($controllerFile)) {
                Response::abort(500, 'Controller not found: ' . $controller);
            }
            require_once $controllerFile;

            $obj = new $controller();
            $obj->$action(...array_values($params));
            return;
        }

        // No route matched
        Response::abort(404, 'ไม่พบหน้าที่ต้องการ');
    }

    /**
     * Writes the shared demo account may not make.
     *
     * Every visitor of /demo signs in as the same account, so the demo keeps
     * its everyday writes (tasks, notes, planner …) for people to try, but not
     * the ones that reach past it: storing uploaded files, minting public
     * links, inviting real users, saving API keys, push subscriptions and
     * anything in settings (password, 2FA, import, account deletion).
     */
    private const DEMO_RESTRICTED = [
        '#^/api/settings(/|$)#',
        '#^/api/files(/|$)#',
        '#^/api/(shares|app-shares)(/|$)#',
        '#^/api/transfer/(start|\d+/(chunk|finish))$#',
        '#^/api/stocks/(screenshots|keys)(/|$)#',
        '#^/api/ai/keys(/|$)#',
        '#^/api/push(/|$)#',
        '#^/api/projects/[^/]+/(share|members)(/|$)#',
        // ไฟล์แนบของงานเก็บไฟล์ลงคลังเหมือน /api/files บัญชีทดลองจึงแนบไม่ได้
        '#^/api/projects/tasks/[^/]+/files(/|$)#',
    ];

    private function isDemoRestricted(string $path): bool
    {
        foreach (self::DEMO_RESTRICTED as $pattern) {
            if (preg_match($pattern, $path)) return Auth::isDemo();
        }
        return false;
    }

    /**
     * Match a path against a pattern with {param} wildcards
     * Returns array of captured params, or null if no match
     */
    private function matchPattern(string $pattern, string $path): ?array
    {
        // Exact match fast path
        if ($pattern === $path) return [];

        // Convert pattern to regex. Names may be camelCase ({fileId}): with
        // [a-z_] only, such a name stayed a literal "{fileId}" and the route
        // never matched anything.
        $regex = preg_replace('/\{[A-Za-z_]+\}/', '([^/]+)', $pattern);
        $regex = '#^' . $regex . '$#';

        // Extract param names from pattern
        preg_match_all('/\{([A-Za-z_]+)\}/', $pattern, $names);
        $paramNames = $names[1];

        if (!preg_match($regex, $path, $matches)) return null;

        array_shift($matches); // remove full match
        return array_combine($paramNames, $matches);
    }
}
