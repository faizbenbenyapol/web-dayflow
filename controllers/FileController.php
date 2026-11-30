<?php
// =====================================================
// controllers/FileController.php
// =====================================================

require_once ROOT . '/models/File.php';
require_once ROOT . '/core/FileStore.php';

class FileController
{
    private function validateName(mixed $name, string $kind = 'ไฟล์'): string
    {
        $name = trim(basename((string)$name));
        if ($name === '' || $name === '.' || $name === '..' || mb_strlen($name) > 255) {
            Response::json(['error' => 'ชื่อ' . $kind . 'ไม่ถูกต้อง'], 422);
        }
        return $name;
    }

    private function validateParent(int $userId, ?int $parentId): void
    {
        if ($parentId === null) return;
        $parent = FileModel::getById($parentId, $userId);
        if (!$parent || $parent['type'] !== 'folder') Response::json(['error' => 'โฟลเดอร์ปลายทางไม่ถูกต้อง'], 422);
    }

    public function index(): void
    {
        $pageTitle  = 'ไฟล์';
        $pageStyle  = 'files';
        $pageScript = 'files';
        $parentId   = null;

        require ROOT . '/views/layout/header.php';
        require ROOT . '/views/files/index.php';
        require ROOT . '/views/layout/footer.php';
    }

    public function folder(string $id): void
    {
        $pageTitle  = 'ไฟล์';
        $pageStyle  = 'files';
        $pageScript = 'files';
        $parentId   = (int)$id;

        require ROOT . '/views/layout/header.php';
        require ROOT . '/views/files/index.php';
        require ROOT . '/views/layout/footer.php';
    }

    // --- API ---

    public function apiList(): void
    {
        $userId   = Auth::userId();
        $parentId = Request::query('parent_id');
        $parentId = ($parentId !== null && $parentId !== '') ? (int)$parentId : null;

        $files       = FileModel::listFolder($userId, $parentId);
        $breadcrumbs = $parentId ? FileModel::getBreadcrumbs($parentId, $userId) : [];

        // ส่งพื้นที่ที่ใช้ไปและโควตารวมไปด้วย หน้าไฟล์ใช้วาดแถบพื้นที่
        Response::json([
            'files'       => $files,
            'breadcrumbs' => $breadcrumbs,
            'usage'       => FileModel::menuUsage($userId),
            'quota'       => FILES_QUOTA_BYTES,
        ]);
    }

    public function apiFolder(): void
    {
        $userId   = Auth::userId();
        $name     = Request::input('name', '');
        $parentId = Request::input('parent_id');
        $parentId = ($parentId !== null && $parentId !== '') ? (int)$parentId : null;

        if (empty($name)) Response::json(['error' => 'กรุณากรอกชื่อโฟลเดอร์'], 422);

        $name = $this->validateName($name, 'โฟลเดอร์');
        $this->validateParent($userId, $parentId);
        $store = FileStore::forUser($userId);
        $id = $store->createFolder($name, $parentId);
        Response::json(['ok' => true, 'id' => $id], 201);
    }

    public function apiUpload(): void
    {
        $userId   = Auth::userId();
        $parentId = Request::input('parent_id');
        $parentId = ($parentId !== null && $parentId !== '') ? (int)$parentId : null;

        $this->validateParent($userId, $parentId);

        // ตรวจขนาด ชนิดจริง และนามสกุลที่ห้าม ที่เดียวกับไฟล์แนบของงาน
        $upload = FileStore::acceptUpload($_FILES['file'] ?? null);

        // เก็บไฟล์บนเซิร์ฟเวอร์ โดยล็อกแถวผู้ใช้ระหว่างตรวจโควตาและเพิ่มแถว
        // สองคำขอพร้อมกันตอนใกล้เต็มจึงผ่านได้ไม่เกินพื้นที่ (EDGE-1)
        $store = FileStore::forUser($userId);
        $db    = DB::conn();
        $db->beginTransaction();
        try {
            DB::run('SELECT id FROM users WHERE id = ? FOR UPDATE', [$userId])->fetchColumn();

            $used = FileModel::menuUsage($userId);
            if ($used + $upload['size'] > FILES_QUOTA_BYTES) {
                $db->rollBack();
                $remaining = max(0, FILES_QUOTA_BYTES - $used);
                Response::json([
                    'error' => 'พื้นที่ไฟล์เต็ม: เหลือ ' . formatBytes($remaining)
                        . ' จาก ' . formatBytes(FILES_QUOTA_BYTES)
                        . ' ไฟล์นี้ ' . formatBytes($upload['size']),
                ], 422);
            }

            $id = $store->upload($upload['tmp'], $upload['name'], $upload['mime'], $upload['size'], $parentId);
            $db->commit();
        } catch (RuntimeException) {
            if ($db->inTransaction()) $db->rollBack();
            Response::json(['error' => 'บันทึกไฟล์ไม่สำเร็จ'], 500);
        }
        Response::json(['ok' => true, 'id' => $id], 201);
    }

    public function apiRename(string $id): void
    {
        $userId  = Auth::userId();
        $fileId  = (int)$id;
        $newName = Request::input('name', '');

        if (!$newName) Response::json(['error' => 'กรุณากรอกชื่อใหม่'], 422);

        $newName = $this->validateName($newName, 'ไฟล์');
        $file = FileModel::getById($fileId, $userId);
        if (!$file) Response::json(['error' => 'ไม่พบไฟล์'], 404);

        $store = FileStore::forUser($userId);
        $store->rename($file, $newName);
        Response::json(['ok' => true]);
    }

    public function apiMove(string $id): void
    {
        $userId      = Auth::userId();
        $fileId      = (int)$id;
        $rawParent   = Request::input('parent_id');
        $newParentId = ($rawParent !== null && $rawParent !== '') ? (int)$rawParent : null;
        $this->validateParent($userId, $newParentId);

        $file = FileModel::getById($fileId, $userId);
        if (!$file) Response::json(['error' => 'ไม่พบไฟล์'], 404);

        $store = FileStore::forUser($userId);
        $ok = $store->move($file, $newParentId);
        if (!$ok) Response::json(['error' => 'ย้ายโฟลเดอร์ไปไว้ในตัวเองหรือโฟลเดอร์ย่อยของมันไม่ได้'], 422);

        Response::json(['ok' => true]);
    }

    public function apiDelete(string $id): void
    {
        $userId = Auth::userId();
        $fileId = (int)$id;

        $file = FileModel::getById($fileId, $userId);
        if (!$file) Response::json(['error' => 'ไม่พบไฟล์'], 404);

        $store = FileStore::forUser($userId);
        $store->delete($file);
        Response::json(['ok' => true]);
    }

    public function apiDownload(string $id): never
    {
        $userId = Auth::userId();
        $fileId = (int)$id;

        $file = FileModel::getById($fileId, $userId);
        if (!$file || $file['type'] !== 'file' || !$file['file_path']) {
            Response::abort(404, 'ไม่พบไฟล์');
        }

        FileStore::send($file, [
            'Content-Type: ' . ($file['mime_type'] ?: 'application/octet-stream'),
            'Content-Disposition: ' . contentDisposition((string)$file['name']),
            'X-Content-Type-Options: nosniff',
            'Cache-Control: no-store',
        ]);
    }

    public function apiFoldersList(): void
    {
        $userId  = Auth::userId();
        $folders = FileModel::allFolders($userId);
        Response::json(['folders' => $folders]);
    }
}
