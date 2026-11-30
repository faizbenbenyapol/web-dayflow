<?php
// =====================================================
// core/FileStore.php — ที่เก็บตัวไฟล์ของเมนูไฟล์ (บนเซิร์ฟเวอร์เท่านั้น)
//
// ตาราง files (FileModel) เป็นสารบัญเดียว FileStore เก็บไบต์ไว้ใต้ uploads/
// แล้วเพิ่ม/แก้แถวในสารบัญผ่าน FileModel ใช้โดย FileController, ShareController
// และไฟล์แนบของงานกับโปรเจค
// =====================================================

require_once ROOT . '/models/File.php';

final class FileStore
{
    /** ที่เก็บของผู้ใช้คนหนึ่ง ผู้เรียกใช้ FileStore::forUser() ไม่สร้างเอง */
    private function __construct(private int $userId)
    {
    }

    /** ที่เก็บของผู้ใช้คนหนึ่ง */
    public static function forUser(int $userId): self
    {
        return new self($userId);
    }

    /**
     * ตรวจไฟล์ที่อัปโหลดมาใน $_FILES[...] ที่เดียวของทั้งแอป (เมนูไฟล์และไฟล์แนบของงาน)
     * ขนาด ชนิดจริงจากเนื้อไฟล์ (ไม่เชื่อ client) และนามสกุลสคริปต์ที่ห้าม ไม่ผ่านจบด้วย 422
     *
     * @param mixed $file รายการหนึ่งของ $_FILES
     * @return array{tmp: string, name: string, mime: string, size: int}
     */
    public static function acceptUpload(mixed $file): array
    {
        if (!is_array($file) || empty($file['tmp_name'])) {
            Response::json(['error' => 'ไม่พบไฟล์'], 422);
        }
        if (!is_uploaded_file($file['tmp_name'])) {
            Response::json(['error' => 'ไฟล์อัปโหลดไม่ถูกต้อง'], 422);
        }
        if ($file['error'] !== UPLOAD_ERR_OK) {
            Response::json(['error' => 'อัปโหลดไม่สำเร็จ: ' . $file['error']], 422);
        }
        if ($file['size'] > MAX_UPLOAD_BYTES) {
            Response::json(['error' => 'ไฟล์ขนาดใหญ่เกินกว่าที่กำหนด (' . formatBytes(MAX_UPLOAD_BYTES) . ')'], 422);
        }

        $finfo    = finfo_open(FILEINFO_MIME_TYPE);
        $mimeType = finfo_file($finfo, $file['tmp_name']) ?: 'application/octet-stream';
        finfo_close($finfo);
        $blocked = ['application/x-php', 'text/x-php', 'application/x-httpd-php', 'application/x-executable', 'text/html'];
        if (in_array($mimeType, $blocked, true)) {
            Response::json(['error' => 'ประเภทไฟล์นี้ไม่อนุญาต'], 422);
        }

        $origName = basename((string)$file['name']);
        $ext      = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
        $blockedExt = ['php', 'php3', 'php4', 'php5', 'php7', 'php8', 'phtml', 'phar', 'cgi', 'pl', 'py', 'sh', 'rb', 'asp', 'aspx', 'jsp'];
        if (in_array($ext, $blockedExt, true)) {
            Response::json(['error' => 'นามสกุลไฟล์นี้ไม่อนุญาต'], 422);
        }

        return ['tmp' => (string)$file['tmp_name'], 'name' => $origName, 'mime' => $mimeType, 'size' => (int)$file['size']];
    }

    /**
     * เก็บไฟล์ที่อัปโหลดมา (ผ่านการตรวจชื่อและชนิดใน FileStore::acceptUpload แล้ว) ลงดิสก์ของเซิร์ฟเวอร์
     * แล้วเพิ่มแถวในสารบัญ
     * $origin = 'menu' สำหรับเมนูไฟล์ หรือ 'project' สำหรับไฟล์แนบของโปรเจกต์
     * @return int id ของแถวใหม่
     * @throws RuntimeException เมื่อย้ายไฟล์ลงดิสก์ของเซิร์ฟเวอร์ไม่ได้
     */
    public function upload(string $tmpPath, string $name, string $mime, int $size, ?int $parentId, string $origin = 'menu'): int
    {
        $relPath = $this->userId . '/' . date('Y-m') . '/' . uuid4() . self::extensionOf($name);
        if (!is_dir(dirname(UPLOAD_DIR . $relPath))) mkdir(dirname(UPLOAD_DIR . $relPath), 0755, true);
        if (!move_uploaded_file($tmpPath, UPLOAD_DIR . $relPath)) throw new RuntimeException('Could not store the upload');
        return FileModel::createFile($this->userId, $name, $mime, $relPath, $size, $parentId, $origin);
    }

    /** สร้างโฟลเดอร์ในสารบัญ @return int id ของแถวใหม่ */
    public function createFolder(string $name, ?int $parentId): int
    {
        return FileModel::createFolder($this->userId, $name, $parentId);
    }

    /** เปลี่ยนชื่อแถวในสารบัญ */
    public function rename(array $row, string $name): void
    {
        FileModel::rename((int)$row['id'], $this->userId, $name);
    }

    /**
     * ย้ายไปโฟลเดอร์อื่น (null = ราก)
     * @return bool false เมื่อจะย้ายโฟลเดอร์ไปไว้ในตัวเองหรือลูกของมัน
     */
    public function move(array $row, ?int $newParentId): bool
    {
        if (FileModel::wouldCreateCycle((int)$row['id'], $this->userId, $newParentId)) return false;
        return FileModel::move((int)$row['id'], $this->userId, $newParentId);
    }

    /** ลบแถวและไฟล์บนเซิร์ฟเวอร์ของแถวลูกที่ยังไม่ได้ย้าย */
    public function delete(array $row): void
    {
        FileModel::delete((int)$row['id'], $this->userId);
    }

    /**
     * ส่งเนื้อไฟล์ของแถวไปที่เบราว์เซอร์ แล้วจบคำขอ ใช้ทั้งเจ้าของและลิงก์แชร์ (EDGE-14)
     * @param array $headers header ของคำตอบ (ชนิด, disposition) ผู้เรียกกำหนด ส่วน Content-Length FileStore ใส่ให้เมื่อรู้
     */
    public static function send(array $row, array $headers): never
    {
        // path จริงต้องอยู่ใต้ uploads/ กัน file_path ที่มี ../ อ่านไฟล์อื่นของเซิร์ฟเวอร์
        $root = realpath(UPLOAD_DIR);
        $path = $row['file_path'] ? realpath(UPLOAD_DIR . $row['file_path']) : false;
        if (!$root || !$path || !is_file($path) || !str_starts_with($path, $root . DIRECTORY_SEPARATOR)) {
            Response::abort(404, 'ไม่พบไฟล์บนเซิร์ฟเวอร์');
        }
        self::emitHeaders($headers, filesize($path));
        readfile($path);
        exit;
    }

    /** ล้าง output ที่ค้าง แล้วส่ง header ของไฟล์ พร้อม Content-Length เมื่อรู้ขนาด */
    private static function emitHeaders(array $headers, ?int $length): void
    {
        while (ob_get_level() > 0) ob_end_clean();
        foreach ($headers as $header) header($header);
        if ($length !== null) header('Content-Length: ' . $length);
    }

    /** ".pdf" จากชื่อไฟล์ หรือ "" ถ้าไม่มีนามสกุล ไฟล์บนดิสก์ใช้ชื่อสุ่ม + นามสกุลเดิม */
    private static function extensionOf(string $name): string
    {
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        return $ext !== '' ? '.' . $ext : '';
    }
}
