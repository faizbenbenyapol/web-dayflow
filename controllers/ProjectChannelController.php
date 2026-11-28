<?php
// =====================================================
// controllers/ProjectChannelController.php — ช่องทางของโปรเจกต์การตลาด
//
// อ่านรายการได้จาก payload ของโพสต์ (channels) จัดการเพิ่ม แก้ชื่อ และลบเป็น
// ผู้ดูแลขึ้นไปเท่านั้น รหัสที่ไม่มี ลบแล้ว อยู่คนละโปรเจค หรือมองไม่เห็น
// ตอบ 404 "ไม่พบช่องทาง" เดียวกัน (กฎใน CLAUDE.md)
// =====================================================

class ProjectChannelController
{
    use ProjectAccess;

    /**
     * ส่งข้อความของ ProjectColumnException ออกเป็น JSON ด้วยรหัสเดิม
     *
     * @param ProjectColumnException $e ข้อยกเว้นที่ model โยนขณะถือ lock
     */
    private static function fail(ProjectColumnException $e): never
    {
        Response::json(['error' => $e->getMessage()], $e->httpStatus);
    }

    /**
     * โหลดช่องทางและโปรเจคเจ้าของ พร้อมปิดด้วย 404 เมื่อมองไม่เห็น
     *
     * @param string $cid รหัสช่องทางจาก URL
     * @return array{channel: array<string, mixed>, project: array<string, mixed>}
     */
    private function loadChannel(string $cid): array
    {
        $channel = ProjectChannel::find((int)$cid);
        $project = $channel ? Project::getById((int)$channel['project_id'], Auth::userId()) : null;
        if (!$channel || !$project) {
            Response::json(['error' => 'ไม่พบช่องทาง'], 404);
        }
        return ['channel' => $channel, 'project' => $project];
    }

    /**
     * POST /api/projects/{id}/channels
     *
     * ผู้ดูแลขึ้นไปเพิ่มช่องทาง body {name}
     *
     * @param string $id รหัสโปรเจคจาก URL
     */
    public function apiCreate(string $id): void
    {
        $project = $this->loadProject((int)$id);
        $this->requireRole($project, 'admin', 'จัดการช่องทาง');
        $projectId = (int)$project['id'];

        try {
            $created = ProjectChannel::create($projectId, Request::json()['name'] ?? null);
        } catch (ProjectColumnException $e) {
            self::fail($e);
        }

        ProjectActivity::log($projectId, Auth::userId(), 'สร้างช่องทาง "' . $created['name'] . '"');
        Response::json(['ok' => true, 'id' => $created['id'], 'name' => $created['name']], 201);
    }

    /**
     * PUT /api/projects/channels/{cid}
     *
     * ผู้ดูแลขึ้นไปเปลี่ยนชื่อช่องทาง body {name}
     *
     * @param string $cid รหัสช่องทางจาก URL
     */
    public function apiUpdate(string $cid): void
    {
        $loaded = $this->loadChannel($cid);
        $this->requireRole($loaded['project'], 'admin', 'จัดการช่องทาง');
        $projectId = (int)$loaded['project']['id'];

        try {
            $renamed = ProjectChannel::rename($projectId, (int)$loaded['channel']['id'], Request::json()['name'] ?? null);
        } catch (ProjectColumnException $e) {
            self::fail($e);
        }

        ProjectActivity::log($projectId, Auth::userId(), 'เปลี่ยนชื่อช่องทาง "' . $renamed['old'] . '" เป็น "' . $renamed['name'] . '"');
        Response::json(['ok' => true, 'name' => $renamed['name']]);
    }

    /**
     * DELETE /api/projects/channels/{cid}
     *
     * ผู้ดูแลขึ้นไปลบช่องทาง โพสต์ที่ติดอยู่หลุดจากช่องทางนี้ตาม FK
     *
     * @param string $cid รหัสช่องทางจาก URL
     */
    public function apiDelete(string $cid): void
    {
        $loaded = $this->loadChannel($cid);
        $this->requireRole($loaded['project'], 'admin', 'จัดการช่องทาง');
        $projectId = (int)$loaded['project']['id'];

        try {
            $name = ProjectChannel::delete($projectId, (int)$loaded['channel']['id']);
        } catch (ProjectColumnException $e) {
            self::fail($e);
        }

        ProjectActivity::log($projectId, Auth::userId(), 'ลบช่องทาง "' . $name . '"');
        Response::json(['ok' => true]);
    }
}
