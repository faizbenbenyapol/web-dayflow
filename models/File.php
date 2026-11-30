<?php
// =====================================================
// models/File.php
// =====================================================

class FileModel
{
    // ------------------------------------------------------------------ //
    // PRIVATE (authenticated) helpers
    // ------------------------------------------------------------------ //

    /**
     * คืนรายการไฟล์/โฟลเดอร์ในโฟลเดอร์ที่กำหนด พร้อมจำนวนงานที่แนบไฟล์
     * โดยโฟลเดอร์จะนับงานที่แนบไฟล์ภายในโฟลเดอร์นั้นรวมทุกชั้นย่อย
     */
    public static function listFolder(int $userId, ?int $parentId): array
    {
        if ($parentId === null) {
            $stmt = DB::run(
                'SELECT id, name, type, mime_type, file_size, file_path, parent_id, created_at,
                        (SELECT COUNT(*) FROM project_task_files a WHERE a.file_id = files.id) AS attached_tasks
                 FROM files WHERE user_id = ? AND parent_id IS NULL
                 ORDER BY type DESC, name ASC',
                [$userId]
            );
        } else {
            $stmt = DB::run(
                'SELECT id, name, type, mime_type, file_size, file_path, parent_id, created_at,
                        (SELECT COUNT(*) FROM project_task_files a WHERE a.file_id = files.id) AS attached_tasks
                 FROM files WHERE user_id = ? AND parent_id = ?
                 ORDER BY type DESC, name ASC',
                [$userId, $parentId]
            );
        }

        $rows = $stmt->fetchAll();

        // รวบรวม id ของโฟลเดอร์ในผลลัพธ์ เพื่อคำนวณจำนวนงานแนบครั้งเดียวหลัง fetchAll
        $folderIds = [];
        foreach ($rows as $row) {
            if (($row['type'] ?? '') === 'folder') {
                $folderIds[] = (int)$row['id'];
            }
        }

        // เติมจำนวนงานที่แนบไฟล์ในโฟลเดอร์รวมชั้นย่อยทับค่าเดิมของแถวที่เป็นโฟลเดอร์
        $folderTaskCounts = self::attachedTasksInFolders($userId, $folderIds);
        foreach ($rows as $i => $row) {
            if (($row['type'] ?? '') === 'folder') {
                $rows[$i]['attached_tasks'] = $folderTaskCounts[(int)$row['id']] ?? 0;
            }
        }

        return $rows;
    }

    /**
     * นับจำนวนงานไม่ซ้ำที่แนบไฟล์ใด ๆ ภายในโฟลเดอร์ที่ระบุรวมทุกชั้นย่อย
     *
     * @param int $userId เจ้าของไฟล์
     * @param list<int> $folderIds รายการ id ของโฟลเดอร์ต้นทาง
     * @return array<int,int> map [folder_id => จำนวนงานไม่ซ้ำ]
     */
    private static function attachedTasksInFolders(int $userId, array $folderIds): array
    {
        // แปลง id เป็น int และตัดค่าซ้ำ ก่อนสร้าง placeholders
        $folderIds = array_values(array_unique(array_map('intval', $folderIds)));
        if ($folderIds === []) {
            return [];
        }

        // สร้าง placeholders ตามจำนวน id โดยไม่ต่อค่าจากผู้ใช้ลงใน SQL
        $placeholders = implode(',', array_fill(0, count($folderIds), '?'));
        $sql = "WITH RECURSIVE tree AS (
                    SELECT id AS root, id
                    FROM files
                    WHERE user_id = ? AND id IN ($placeholders)
                    UNION ALL
                    SELECT t.root, f.id
                    FROM files f
                    JOIN tree t ON f.parent_id = t.id
                )
                SELECT t.root AS folder_id, COUNT(DISTINCT a.task_id) AS task_count
                FROM tree t
                JOIN project_task_files a ON a.file_id = t.id
                GROUP BY t.root";

        $params = array_merge([$userId], $folderIds);
        $rows = DB::run($sql, $params)->fetchAll();

        // เริ่มค่าทุกโฟลเดอร์เป็น 0 เพื่อให้โฟลเดอร์ที่ไม่มีไฟล์แนบยังได้ค่า 0
        $counts = array_fill_keys($folderIds, 0);
        foreach ($rows as $row) {
            $counts[(int)$row['folder_id']] = (int)$row['task_count'];
        }

        return $counts;
    }

    public static function getById(int $id, int $userId): ?array
    {
        return DB::run(
            'SELECT * FROM files WHERE id = ? AND user_id = ?',
            [$id, $userId]
        )->fetch() ?: null;
    }

    // ------------------------------------------------------------------ //
    // PUBLIC (no auth) helpers — used by share links
    // ------------------------------------------------------------------ //

    /**
     * Get a file row without requiring user ownership (for public share links)
     */
    public static function getByIdPublic(int $id): ?array
    {
        return DB::run(
            'SELECT * FROM files WHERE id = ?',
            [$id]
        )->fetch() ?: null;
    }

    /**
     * List children of a folder without auth (for public folder shares)
     */
    public static function listFolderPublic(int $folderId): array
    {
        return DB::run(
            'SELECT id, name, type, mime_type, file_size, file_path, parent_id, created_at
             FROM files WHERE parent_id = ?
             ORDER BY type DESC, name ASC',
            [$folderId]
        )->fetchAll();
    }

    // ------------------------------------------------------------------ //
    // Writes
    // ------------------------------------------------------------------ //

    /** เพิ่มโฟลเดอร์ในสารบัญ @return int id ของแถวใหม่ */
    public static function createFolder(int $userId, string $name, ?int $parentId): int
    {
        DB::run(
            'INSERT INTO files (user_id, parent_id, name, type) VALUES (?, ?, ?, "folder")',
            [$userId, $parentId, $name]
        );
        return (int)DB::conn()->lastInsertId();
    }

    /**
     * พื้นที่ที่นับโควตา (ไบต์): ไฟล์ origin 'menu' ทั้งหมด และไฟล์ 'project' ที่ไม่มีงาน
     * ใบเสร็จ หรือโลโก้ไหนอ้างถึงแล้ว (CR-1) คำนวณตอนนับ ไม่ได้เก็บไว้ในแถว เพราะการลบงาน
     * หรือโปรเจกต์ลบแถวไฟล์แนบด้วย FK cascade ซึ่งไม่ผ่านโค้ด PHP
     */
    public static function menuUsage(int $userId): int
    {
        return (int)DB::run(
            "SELECT COALESCE(SUM(f.file_size), 0) FROM files f
             WHERE f.user_id = ? AND f.type = 'file'
               AND (f.origin = 'menu'
                    OR NOT (EXISTS (SELECT 1 FROM project_task_files a WHERE a.file_id = f.id)
                         OR EXISTS (SELECT 1 FROM project_expense_receipts r WHERE r.file_id = f.id)
                         OR EXISTS (SELECT 1 FROM projects p WHERE p.issuer_logo_file_id = f.id)))",
            [$userId]
        )->fetchColumn();
    }

    /**
     * เพิ่มไฟล์ในสารบัญ ตัวไบต์อยู่บนเซิร์ฟเวอร์ที่ $filePath
     * $origin = 'menu' สำหรับไฟล์ที่อัปจากเมนูไฟล์, 'project' สำหรับไฟล์แนบของโปรเจกต์
     */
    public static function createFile(int $userId, string $name, string $mimeType, ?string $filePath, int $fileSize, ?int $parentId, string $origin = 'menu'): int
    {
        DB::run(
            'INSERT INTO files (user_id, parent_id, name, type, mime_type, file_path, file_size, origin)
             VALUES (?, ?, ?, "file", ?, ?, ?, ?)',
            [$userId, $parentId, $name, $mimeType, $filePath, $fileSize, $origin]
        );
        return (int)DB::conn()->lastInsertId();
    }

    public static function rename(int $id, int $userId, string $newName): bool
    {
        return DB::run(
            'UPDATE files SET name = ? WHERE id = ? AND user_id = ?',
            [$newName, $id, $userId]
        )->rowCount() > 0;
    }

    /** ย้ายไปไว้ใต้ $newParentId จะทำให้โฟลเดอร์อยู่ในตัวเองหรือในลูกของมันไหม */
    public static function wouldCreateCycle(int $id, int $userId, ?int $newParentId): bool
    {
        return $newParentId !== null && ($id === $newParentId || in_array($id, self::getAncestorIds($newParentId, $userId), true));
    }

    /**
     * ย้ายไฟล์หรือโฟลเดอร์ไปโฟลเดอร์อื่น (null = ราก) @return bool false เมื่อเกิดวงวน
     * ไฟล์ที่ย้ายไปโฟลเดอร์อื่นจริงกลายเป็นไฟล์ของเมนูไฟล์ (origin 'menu') จึงนับโควตา (CR-1)
     * ตั้ง origin ก่อน parent_id เพราะ MariaDB อ่านค่าใหม่ของคอลัมน์ที่ SET ไปแล้วในคำสั่งเดียวกัน
     */
    public static function move(int $id, int $userId, ?int $newParentId): bool
    {
        if (self::wouldCreateCycle($id, $userId, $newParentId)) return false;
        return DB::run(
            "UPDATE files
             SET origin = IF(type = 'file' AND NOT (parent_id <=> ?), 'menu', origin), parent_id = ?
             WHERE id = ? AND user_id = ?",
            [$newParentId, $newParentId, $id, $userId]
        )->rowCount() > 0;
    }

    public static function delete(int $id, int $userId): bool
    {
        $file = self::getById($id, $userId);
        if (!$file) return false;

        // If file, delete physical file
        if ($file['type'] === 'file' && $file['file_path']) {
            $physPath = UPLOAD_DIR . $file['file_path'];
            if (file_exists($physPath)) {
                @unlink($physPath);
            }
        }

        // If folder, recursively delete children
        if ($file['type'] === 'folder') {
            self::deleteChildren($id, $userId);
        }

        DB::run('DELETE FROM files WHERE id = ? AND user_id = ?', [$id, $userId]);
        return true;
    }

    // ------------------------------------------------------------------ //
    // Navigation
    // ------------------------------------------------------------------ //

    public static function getBreadcrumbs(int $folderId, int $userId): array
    {
        $crumbs = [];
        $id = $folderId;

        while ($id) {
            $row = self::getById($id, $userId);
            if (!$row) break;
            array_unshift($crumbs, ['id' => $row['id'], 'name' => $row['name']]);
            $id = $row['parent_id'];
        }
        return $crumbs;
    }

    /**
     * Get all ancestor IDs of a folder (for cycle detection during move)
     */
    private static function getAncestorIds(int $folderId, int $userId): array
    {
        $ids = [];
        $id  = $folderId;
        while ($id) {
            $row = self::getById($id, $userId);
            if (!$row) break;
            $ids[] = (int)$row['id'];
            $id    = $row['parent_id'];
        }
        return $ids;
    }

    /**
     * Get all direct folders of a user (for move dialog)
     */
    public static function allFolders(int $userId): array
    {
        return DB::run(
            'SELECT id, name, parent_id FROM files
             WHERE user_id = ? AND type = "folder"
             ORDER BY name ASC',
            [$userId]
        )->fetchAll();
    }

    // ------------------------------------------------------------------ //
    // Private helpers
    // ------------------------------------------------------------------ //

    private static function deleteChildren(int $folderId, int $userId): void
    {
        $children = DB::run(
            'SELECT id, type, file_path FROM files WHERE parent_id = ? AND user_id = ?',
            [$folderId, $userId]
        )->fetchAll();

        foreach ($children as $child) {
            if ($child['type'] === 'folder') {
                self::deleteChildren((int)$child['id'], $userId);
            } elseif ($child['file_path']) {
                $physPath = UPLOAD_DIR . $child['file_path'];
                if (file_exists($physPath)) @unlink($physPath);
            }
        }

        DB::run('DELETE FROM files WHERE parent_id = ? AND user_id = ?', [$folderId, $userId]);
    }
}
