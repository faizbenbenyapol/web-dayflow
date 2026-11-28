<?php
// =====================================================
// controllers/ProjectCampaignController.php — แคมเปญของโปรเจกต์การตลาด
//
// อ่านรายการได้จาก payload ของโพสต์ (campaigns) สร้าง แก้ (พร้อมผลลัพธ์) และลบ
// เป็นผู้ดูแลขึ้นไปเท่านั้น (ตารางสิทธิ์: ตั้งค่าโปรเจกต์ งบ) รหัสที่ไม่มี ลบแล้ว
// อยู่คนละโปรเจค หรือมองไม่เห็น ตอบ 404 "ไม่พบแคมเปญ" เดียวกัน
// คนดูลิงก์แชร์ไม่เห็นแคมเปญเลย (มีตัวเลขเงินและผลลัพธ์ — D-5) เพราะ payload
// ไม่ส่ง campaigns ให้แขก route เหล่านี้จึงตอบแขกเป็น 404 เหมือนไม่พบ
// =====================================================

class ProjectCampaignController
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
     * โหลดแคมเปญและโปรเจคเจ้าของ พร้อมปิดด้วย 404 เมื่อมองไม่เห็น
     *
     * @param string $cid รหัสแคมเปญจาก URL
     * @return array{campaign: array<string, mixed>, project: array<string, mixed>}
     */
    private function loadCampaign(string $cid): array
    {
        // แขกลิงก์แชร์ไม่เห็นแคมเปญ (D-5): ตอบ 404 เดียวกับรหัสที่ไม่มี เพื่อไม่บอกว่ามีแคมเปญอยู่
        if (Auth::userId() <= 0) {
            Response::json(['error' => 'ไม่พบแคมเปญ'], 404);
        }
        $campaign = ProjectCampaign::find((int)$cid);
        $project = $campaign ? Project::getById((int)$campaign['project_id'], Auth::userId()) : null;
        if (!$campaign || !$project) {
            Response::json(['error' => 'ไม่พบแคมเปญ'], 404);
        }
        return ['campaign' => $campaign, 'project' => $project];
    }

    /**
     * POST /api/projects/{id}/campaigns
     *
     * ผู้ดูแลขึ้นไปสร้างแคมเปญ body {name, goal?, start_date?, end_date?, budget?,
     * spent?, metric?, results?}
     *
     * @param string $id รหัสโปรเจคจาก URL
     */
    public function apiCreate(string $id): void
    {
        // แขกลิงก์แชร์ไม่เห็นแคมเปญ (D-5): ตอบ 404 เหมือนโปรเจกต์ที่ไม่มีอยู่
        if (Auth::userId() <= 0) {
            Response::json(['error' => 'ไม่พบข้อมูลโปรเจค'], 404);
        }
        $project = $this->loadProject((int)$id);
        $this->requireRole($project, 'admin', 'จัดการแคมเปญ');
        $projectId = (int)$project['id'];

        try {
            $created = ProjectCampaign::create($projectId, Request::json());
        } catch (ProjectColumnException $e) {
            self::fail($e);
        }

        ProjectActivity::log($projectId, Auth::userId(), 'สร้างแคมเปญใหม่');
        Response::json(['ok' => true, 'id' => $created, 'campaigns' => ProjectCampaign::listForProject($projectId)], 201);
    }

    /**
     * PUT /api/projects/campaigns/{cid}
     *
     * ผู้ดูแลขึ้นไปแก้แคมเปญ เขียนเฉพาะคีย์ที่ส่งมา ผลลัพธ์ส่งมาเมื่อไหร่แทนทั้งชุด
     *
     * @param string $cid รหัสแคมเปญจาก URL
     */
    public function apiUpdate(string $cid): void
    {
        $loaded = $this->loadCampaign($cid);
        $this->requireRole($loaded['project'], 'admin', 'จัดการแคมเปญ');
        $projectId = (int)$loaded['project']['id'];

        try {
            $changed = ProjectCampaign::update($projectId, (int)$loaded['campaign']['id'], Request::json());
        } catch (ProjectColumnException $e) {
            self::fail($e);
        }

        if ($changed) {
            ProjectActivity::log($projectId, Auth::userId(), 'แก้แคมเปญ "' . $loaded['campaign']['name'] . '"');
        }
        Response::json(['ok' => true, 'campaigns' => ProjectCampaign::listForProject($projectId)]);
    }

    /**
     * DELETE /api/projects/campaigns/{cid}
     *
     * ผู้ดูแลขึ้นไปลบแคมเปญ ผลลัพธ์หายตาม FK โพสต์ที่ผูกไว้กลายเป็นไม่ผูกแคมเปญ
     *
     * @param string $cid รหัสแคมเปญจาก URL
     */
    public function apiDelete(string $cid): void
    {
        $loaded = $this->loadCampaign($cid);
        $this->requireRole($loaded['project'], 'admin', 'จัดการแคมเปญ');
        $projectId = (int)$loaded['project']['id'];

        try {
            $name = ProjectCampaign::delete($projectId, (int)$loaded['campaign']['id']);
        } catch (ProjectColumnException $e) {
            self::fail($e);
        }

        ProjectActivity::log($projectId, Auth::userId(), 'ลบแคมเปญ "' . $name . '"');
        Response::json(['ok' => true, 'campaigns' => ProjectCampaign::listForProject($projectId)]);
    }
}
