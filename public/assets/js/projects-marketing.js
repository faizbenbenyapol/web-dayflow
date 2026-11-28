/* =====================================================
   projects-marketing.js — เครื่องมือของโปรเจกต์การตลาดและคอนเทนต์ (P2)

   ปฏิทินคอนเทนต์ที่ลากโพสต์เปลี่ยนวันได้ ช่องทาง การอนุมัติโพสต์ และแคมเปญ
   โพสต์คืองานของโปรเจกต์เดิม (project_tasks) จึงแชร์ state กับ projects.js
   และโหลดหลัง projects-board.js ก่อน projects-views.js
   แขกลิงก์แชร์เห็นบอร์ดและปฏิทินแบบอ่านอย่างเดียว ไม่เห็นแคมเปญและการอนุมัติ (D-5)
===================================================== */

let contentCalMonth = null;             // เดือนที่เปิดอยู่ของปฏิทินคอนเทนต์
let taskChannelIds = [];                // ช่องทางที่เลือกไว้ของโพสต์ในแผง บันทึกพร้อมปุ่ม "บันทึกงาน"
let taskChannelsTouched = false;        // true เมื่อผู้ใช้เพิ่ม/เอาช่องทางออกเอง
let taskCampaignTouched = false;        // true เมื่อผู้ใช้เปลี่ยนแคมเปญเอง
let scheduleTouched = false;            // true เมื่อผู้ใช้แก้วันนัดโพสต์ในแผงเอง (กันทับค่าที่คนอื่นลากไป — ผู้ตรวจอิสระ P2)

/** ชื่อภาษาไทยของสถานะการอนุมัติ ใช้ทั้งป้ายการ์ดและแผงรายละเอียด */
const APPROVAL_LABEL = {
    pending: 'รออนุมัติ',
    approved: 'อนุมัติแล้ว',
    changes_requested: 'ขอแก้',
};

/** ชื่อภาษาไทยของผลลัพธ์แคมเปญ ใช้ในการ์ดแคมเปญและช่องตัวหาร */
const CAMPAIGN_METRIC_LABEL = { seen: 'ยอดเห็น', clicks: 'คลิก', leads: 'ลูกค้าเป้าหมาย', sales: 'ยอดขาย' };

/** สีพื้นของชิปช่องทาง หมุนตามลำดับที่ตั้งในแท็บตั้งค่า (คลาสอยู่ใน projects.css) */
const CHANNEL_COLORS = ['fb', 'ig', 'tt', 'line', 'yt', 'web', 'mail'];

/** true เมื่อโปรเจกต์ที่เปิดอยู่เป็นประเภทการตลาด */
function isMarketingProject() {
    return !!(activeProjectData && activeProjectData.project && activeProjectData.project.type === 'marketing');
}

/** ช่องทางทั้งหมดของโปรเจกต์ที่เปิดอยู่ [{id, name}] */
function projectChannels() {
    return (activeProjectData && activeProjectData.channels) || [];
}

/** แคมเปญทั้งหมดของโปรเจกต์ (แขกลิงก์แชร์ไม่มีข้อมูลนี้ — D-5) */
function projectCampaigns() {
    return (activeProjectData && activeProjectData.campaigns) || [];
}

/** ชื่อช่องทางจากรหัส คืน null เมื่อรหัสไม่มีในโปรเจค (ถูกลบขณะเปิดแผง) */
function channelName(id) {
    const found = projectChannels().find(channel => Number(channel.id) === Number(id));
    return found ? found.name : null;
}

/** คลาสสีของช่องทางตามลำดับที่ตั้ง (sort) จำกัดชุดสีที่มี */
function channelColorClass(channelId) {
    const channels = projectChannels();
    const index = channels.findIndex(channel => Number(channel.id) === Number(channelId));
    return CHANNEL_COLORS[index >= 0 ? index % CHANNEL_COLORS.length : 0];
}

/** จุด/ป้ายช่องทางหนึ่งช่อง ชื่อบอกช่องทางเองจึงไม่พึ่งสี */
function channelChip(channelId, withName = true) {
    const name = channelName(channelId);
    if (name === null) return '';
    const color = channelColorClass(channelId);
    return withName
        ? '<span class="ch ch-' + color + '"><i></i>' + escHtml(name) + '</span>'
        : '<span class="ch-dot ch-' + color + '" title="' + escHtml(name) + '"><i></i></span>';
}

/** ป้ายสถานะอนุมัติของโพสต์ คืนสตริงว่างเมื่อยังไม่ส่งขออนุมัติ */
function approvalBadge(task) {
    const approval = task.approval_state || 'none';
    const label = APPROVAL_LABEL[approval];
    if (!label) return '';
    return '<span class="appr appr-' + escHtml(approval) + '" title="สถานะการอนุมัติ">' + escHtml(label) + '</span>';
}

/** แผง/ช่องของโพสต์จัดการได้เมื่อไม่ใช่แขกและไม่ใช่ผู้ดูอย่างเดียว */
function canEditMarketingExtras() {
    return !isShareGuest() && !isViewer();
}

/** งานในแผงปัจจุบันจากรหัสที่อ่านจากฟอร์ม (มีใน projects-tasklinks.js ของ P1) */

/* ── โครงหน้า: แท็บปฏิทินคอนเทนต์และแคมเปญแสดงเฉพาะโปรเจกต์การตลาด ── */

/** แสดง/ซ่อนแท็บของการตลาด เรียกจาก renderTaskViews ทุกครั้งที่วาดหน้าใหม่ */
function renderMarketingChrome() {
    const marketing = isMarketingProject();
    show('tabContent', marketing);
    // แขกไม่เห็นแคมเปญ (มีตัวเลขเงินและผลลัพธ์ — D-5) แต่เห็นปฏิทินคอนเทนต์แบบอ่านอย่างเดียว
    show('tabCampaigns', marketing && !isShareGuest());
    if (!marketing && (projectSettingsTab === 'content' || projectSettingsTab === 'campaigns')) {
        showProjectTab('board');
    }
    if (isShareGuest() && projectSettingsTab === 'campaigns') {
        showProjectTab('board');
    }
}

/** หัวข้อ "ช่องทาง" ในแผงตั้งค่า แสดงเฉพาะโปรเจกต์การตลาด */
function renderMarketingSettings() {
    const project = activeProjectData && activeProjectData.project;
    const marketing = !!project && project.type === 'marketing';
    const nav = document.getElementById('settingsNavMarketing');
    if (nav) nav.hidden = !marketing;
    if (!marketing) {
        if (projectSettingsSection === 'marketing') showSettingsSection('team');
        return;
    }
    const admin = isProjectAdmin();
    const box = document.getElementById('channelsSettingsList');
    const form = document.getElementById('channelAddForm');
    if (box) {
        box.innerHTML = projectChannels().length
            ? projectChannels().map(channel => '<span class="comp-chip ch-chip">'
                + '<span class="ch ch-' + channelColorClass(channel.id) + '"><i></i>' + escHtml(channel.name) + '</span>'
                + (admin
                    ? '<button type="button" class="icon-btn sm" data-act="renameChannel" data-args="[' + Number(channel.id) + ']" aria-label="เปลี่ยนชื่อช่องทาง: ' + escHtml(channel.name) + '"><svg class="icon" aria-hidden="true"><use href="#i-edit"/></svg></button>'
                    + '<button type="button" class="icon-btn sm danger" data-act="removeChannel" data-args="[' + Number(channel.id) + ']" aria-label="ลบช่องทาง: ' + escHtml(channel.name) + '">×</button>'
                    : '')
                + '</span>').join('')
            : '<p class="proj-note">ยังไม่มีช่องทาง เพิ่มช่องทางแรกด้านล่าง</p>';
    }
    if (form) form.hidden = !admin;
}

/** เพิ่มช่องทางจากฟอร์มในแผงตั้งค่า แล้วโหลดโปรเจกต์ใหม่ให้ทุกแท็บตาม */
async function submitAddChannel(e) {
    e.preventDefault();
    if (!isProjectAdmin() || !activeProjectId) return;
    const input = document.getElementById('channelNameInput');
    const name = input.value.trim();
    formErrorLine('channelError', '');
    if (!name) { input.focus(); return; }
    try {
        await apiFetch(BASE_URL + '/api/projects/' + activeProjectId + '/channels', {
            method: 'POST',
            body: JSON.stringify({ name })
        });
        toast('เพิ่มช่องทางแล้ว');
        await selectProject(activeProjectId);
    } catch (err) {
        formErrorLine('channelError', err.message || 'เพิ่มช่องทางไม่สำเร็จ ลองอีกครั้ง');
    }
}

/** เปลี่ยนชื่อช่องทางด้วยกล่องถามของ DayFlow โพสต์ที่ติดอยู่ยังติดกับช่องทางเดิม */
async function renameChannel(id) {
    if (!isProjectAdmin()) return;
    const current = channelName(id);
    if (current === null) return;
    const name = (await askText({
        title: 'เปลี่ยนชื่อช่องทาง',
        label: 'ชื่อใหม่',
        value: current,
        okLabel: 'บันทึก',
        required: true
    }) || '').trim();
    if (!name || name === current) return;
    try {
        await apiFetch(BASE_URL + '/api/projects/channels/' + Number(id), {
            method: 'PUT',
            body: JSON.stringify({ name })
        });
        toast('เปลี่ยนชื่อช่องทางแล้ว');
        await selectProject(activeProjectId);
    } catch (err) {
        toast(err.message || 'เปลี่ยนชื่อไม่สำเร็จ', 'danger');
    }
}

/** ลบช่องทางหลังยืนยัน โพสต์ที่ติดอยู่หลุดจากช่องทางนี้ตาม FK ของฐานข้อมูล */
async function removeChannel(id) {
    if (!isProjectAdmin()) return;
    const name = channelName(id);
    if (name === null) return;
    if (!await confirmAction('ลบช่องทาง "' + name + '" แล้วโพสต์ที่ติดอยู่จะไม่มีช่องทางนี้ ตัวกรองใช้ชื่อนี้ไม่ได้อีก', 'ลบช่องทาง', 'ลบช่องทางนี้?')) return;
    try {
        await apiFetch(BASE_URL + '/api/projects/channels/' + Number(id), { method: 'DELETE' });
        toast('ลบช่องทางแล้ว');
        await selectProject(activeProjectId);
    } catch (err) {
        toast(err.message || 'ลบช่องทางไม่สำเร็จ', 'danger');
    }
}

/* ── บอร์ด: การ์ดโพสต์ของโปรเจกต์การตลาด ── */

/**
 * การ์ดโพสต์: ต่อยอดการ์ดทั่วไปด้วยป้ายช่องทาง วันนัดโพสต์ และป้ายอนุมัติ
 * ป้ายอนุมัติเป็นข้อความ (รออนุมัติ/ขอแก้) จึงแยกได้แม้ไม่เห็นสี
 */
function renderMarketingKanbanCard(task) {
    const viewer = isViewer();
    const title = escHtml(task.title);
    const priority = (task.priority || 'Medium');
    const chips = (task.channel_ids || []).map(id => channelChip(id)).join('');
    const scheduled = task.scheduled_at ? formatDateTimeShort(task.scheduled_at) : '';

    return '<div class="kanban-card" data-id="' + task.id + '" data-priority="' + escHtml(priority.toLowerCase()) + '">'
        + '<div class="kcard-top">'
        + (chips || '<span class="kcard-note">ไม่มีช่องทาง</span>')
        + approvalBadge(task)
        + '</div>'
        + '<div class="kanban-card-title">' + title + '</div>'
        + '<div class="kcard-meta">'
        + (scheduled ? '<span class="kcard-due">' + escHtml(scheduled) + '</span>' : '')
        + taskDue(task)
        + (task.assignee_name ? '<span class="kcard-who" title="ผู้รับผิดชอบ: ' + escHtml(task.assignee_name) + '">' + escHtml(task.assignee_name) + '</span>' : '')
        + '</div>'
        + (viewer ? '' : '<div class="kcard-actions">'
            + '<button type="button" class="icon-btn sm" data-act="openEditTask" data-args="[' + task.id + ']" aria-label="แก้ไขงาน: ' + title + '"><svg class="icon" aria-hidden="true"><use href="#i-edit"/></svg></button>'
            + '<button type="button" class="icon-btn sm" data-act="deleteTask" data-args="[' + task.id + ']" aria-label="ลบงาน: ' + title + '"><svg class="icon" aria-hidden="true"><use href="#i-trash"/></svg></button>'
            + '</div>')
        + '</div>';
}

/** "30 พ.ย. 09:30" จาก "2026-11-30 09:30:00" ใช้วันตามเครื่องผู้ใช้ (serverToday ไม่เกี่ยว เพราะเป็นการแสดง) */
function formatDateTimeShort(stamp) {
    const d = new Date(String(stamp).replace(' ', 'T'));
    const day = d.toLocaleDateString('th-TH', { day: 'numeric', month: 'short' });
    const time = d.toLocaleTimeString('th-TH', { hour: '2-digit', minute: '2-digit' });
    return day + ' ' + time;
}

/* ── ปฏิทินคอนเทนต์ (REQ-M3, EDGE-M1) ── */

/** ตั้งเดือนของปฏิทินคอนเทนต์เป็นเดือนปัจจุบันตามเวลาเซิร์ฟเวอร์ */
function contentCalResetMonth() {
    const parts = serverToday().split('-').map(Number);
    contentCalMonth = { y: parts[0], m: parts[1] - 1 };
}

/** ย้ายเดือนของปฏิทินคอนเทนต์ ±1 แล้ววาดใหม่ */
function navContentCalendar(delta) {
    if (!contentCalMonth) contentCalResetMonth();
    const next = new Date(Date.UTC(contentCalMonth.y, contentCalMonth.m + Number(delta), 1));
    contentCalMonth = { y: next.getUTCFullYear(), m: next.getUTCMonth() };
    renderContentCalendar();
}

/** เติมตัวเลือกกรองช่องทางของปฏิทิน ค้างค่าที่เลือกไว้ข้ามแท็บด้วย taskView.channel */
function buildContentChannelFilter() {
    const select = document.getElementById('contentChannelFilter');
    if (!select) return;
    const channels = projectChannels();
    if (!channels.some(channel => String(channel.id) === String(taskView.channel))) taskView.channel = '';
    select.innerHTML = '<option value="">ทุกช่องทาง</option>' + channels.map(channel =>
        '<option value="' + Number(channel.id) + '">' + escHtml(channel.name) + '</option>').join('');
    select.value = taskView.channel || '';
}

/** เปลี่ยนกรองช่องทาง บันทึกลง taskView (ค้างข้ามแท็บเหมือนตัวกรองเดิม) แล้ววาดทุกมุมมองใหม่ */
function setContentChannelFilter(value) {
    taskView.channel = value == null ? '' : String(value);
    saveTaskView();
    renderTaskViews();
}

/** วาดปฏิทินคอนเทนต์รายเดือน พร้อมชิปโพสต์ตามช่องทางและรายการ "ยังไม่ลงวัน" */
function renderContentCalendar() {
    if (!isMarketingProject() || !activeProjectData) return;
    if (!contentCalMonth) contentCalResetMonth();
    buildContentChannelFilter();

    const titleEl = document.getElementById('contentCalTitle');
    if (titleEl) titleEl.textContent = THAI_MONTHS[contentCalMonth.m] + ' ' + (contentCalMonth.y + 543);

    const filter = taskView.channel || '';
    const all = (activeProjectData.tasks || []).filter(task => {
        if (filter) return (task.channel_ids || []).some(id => Number(id) === Number(filter));
        return true;
    });
    const byDate = new Map();
    const unscheduled = [];
    all.forEach(task => {
        if (!task.scheduled_at) { unscheduled.push(task); return; }
        const day = String(task.scheduled_at).slice(0, 10);
        if (!byDate.has(day)) byDate.set(day, []);
        byDate.get(day).push(task);
    });

    const today = serverToday();
    const grid = document.getElementById('contentCalGrid');
    if (grid) {
        const offset = new Date(Date.UTC(contentCalMonth.y, contentCalMonth.m, 1)).getUTCDay();
        const daysInMonth = new Date(Date.UTC(contentCalMonth.y, contentCalMonth.m + 1, 0)).getUTCDate();
        const rows = Math.max(5, Math.ceil((offset + daysInMonth) / 7));
        let html = ['อา', 'จ', 'อ', 'พ', 'พฤ', 'ศ', 'ส'].map(label => '<div class="dow">' + label + '</div>').join('');
        for (let i = 0; i < rows * 7; i++) {
            const cellDate = new Date(Date.UTC(contentCalMonth.y, contentCalMonth.m, i - offset + 1));
            const y = cellDate.getUTCFullYear();
            const m = cellDate.getUTCMonth();
            const d = cellDate.getUTCDate();
            const key = isoDateStr(y, m + 1, d);
            const other = m !== contentCalMonth.m || y !== contentCalMonth.y;
            const chips = other ? '' : (byDate.get(key) || []).map(task => contentChipHtml(task, key)).join('');
            html += '<div class="cal-cell' + (other ? ' other' : '') + (key === today ? ' today' : '') + '"'
                + (key === today ? ' aria-current="date"' : '') + ' data-day="' + key + '">'
                + '<span class="d">' + d + '</span>' + chips + '</div>';
        }
        grid.innerHTML = html;
    }

    const unscheduledEl = document.getElementById('contentUnscheduled');
    if (unscheduledEl) {
        unscheduledEl.innerHTML = unscheduled.length
            ? '<h4>ยังไม่ลงวัน (' + unscheduled.length + ')</h4><div class="unscheduled-chips">'
                + unscheduled.map(task => contentChipHtml(task, null)).join('') + '</div>'
            : '';
    }
}

/** ชิปโพสต์หนึ่งอันในปฏิทิน พื้นสีตามช่องทางแรกที่ผูก โพสต์รออนุมัติเส้นประ */
function contentChipHtml(task, dayKey) {
    const approval = task.approval_state || 'none';
    const colorClass = (task.channel_ids || []).length ? channelColorClass(task.channel_ids[0]) : 'none';
    const firstChannel = (task.channel_ids || []).length ? channelName(task.channel_ids[0]) : null;
    return '<span class="post-chip chip-' + escHtml(colorClass) + (approval === 'pending' ? ' pending' : '') + '"'
        + (dayKey !== null ? ' data-day="' + escHtml(dayKey) + '"' : ' data-unscheduled="1"')
        + ' data-task="' + Number(task.id) + '"'
        + ' data-act="openEditTask" data-args="[' + Number(task.id) + ']">'
        + escHtml(task.title || '')
        + '<small>' + escHtml(firstChannel || 'ไม่มีช่องทาง') + (approval === 'pending' ? ' · รออนุมัติ' : '') + '</small></span>';
}

/** ลากชิปโพสต์จากปฏิทินไปวันอื่น (Q-1): ปล่อยแล้ว PATCH scheduled_at เก็บเวลาเดิม */
function initContentCalendarDrag() {
    const panel = document.getElementById('contentPanel');
    if (!panel || panel.dataset.dragBound === '1') return;
    panel.dataset.dragBound = '1';
    panel.addEventListener('pointerdown', e => {
        const chip = e.target.closest('.post-chip');
        if (!chip) return;
        if (isShareGuest() || isViewer()) return;
        e.preventDefault();
        const taskId = Number(chip.dataset.task);
        const task = (activeProjectData.tasks || []).find(item => Number(item.id) === taskId);
        if (!task) return;
        const originalTime = task.scheduled_at ? String(task.scheduled_at).slice(11, 16) : '09:00';
        let hovered = null;
        const move = ev => {
            const cell = document.elementFromPoint(ev.clientX, ev.clientY)?.closest('.cal-cell');
            if (hovered && hovered !== cell) hovered.classList.remove('drop-ok');
            hovered = cell && !cell.classList.contains('other') ? cell : null;
            if (hovered) hovered.classList.add('drop-ok');
        };
        const up = ev => {
            document.removeEventListener('pointermove', move);
            document.removeEventListener('pointerup', up);
            if (hovered) {
                hovered.classList.remove('drop-ok');
                const day = hovered.dataset.day;
                if (day && day !== String(task.scheduled_at).slice(0, 10)) {
                    saveScheduledAt(taskId, day + ' ' + originalTime);
                }
            }
        };
        document.addEventListener('pointermove', move);
        document.addEventListener('pointerup', up);
    });
}

/** บันทึกวันนัดโพสต์หลังลาก แล้วโหลดโปรเจกต์ใหม่ให้ปฏิทินและบอร์ดตรงกัน */
async function saveScheduledAt(taskId, when) {
    try {
        await apiFetch(BASE_URL + '/api/projects/tasks/' + Number(taskId), {
            method: 'PUT',
            body: JSON.stringify({ scheduled_at: when })
        });
        toast('ย้ายวันนัดโพสต์แล้ว', 'success');
        await selectProject(activeProjectId);
    } catch (err) {
        toast(err.message || 'ย้ายวันไม่สำเร็จ ลองอีกครั้ง', 'danger');
    }
}

/** สร้างโพสต์ใหม่จากปฏิทิน: ถามชื่อ ลงคอลัมน์แรกของกลุ่ม "ยังไม่เริ่ม" */
async function createPostFromCalendar() {
    if (!isMarketingProject() || isViewer()) return;
    const title = (await askText({
        title: 'สร้างโพสต์',
        message: 'โพสต์ใหม่จะอยู่ขั้นแรกของบอร์ด แล้วเลือกช่องทางและวันนัดในรายละเอียด',
        label: 'ชื่อโพสต์',
        okLabel: 'สร้าง',
        required: true
    }) || '').trim();
    if (!title) return;
    const firstTodo = projectColumns().find(column => column.grp === 'todo');
    if (!firstTodo) { toast('ไม่พบคอลัมน์แรกของบอร์ด', 'danger'); return; }
    try {
        const created = await apiFetch(BASE_URL + '/api/projects/' + activeProjectId + '/tasks', {
            method: 'POST',
            body: JSON.stringify({ title, column_id: Number(firstTodo.id) })
        });
        toast('สร้างโพสต์แล้ว');
        await selectProject(activeProjectId);
        await refreshProjectList();
        openEditTask(created.id);
    } catch (err) {
        toast(err.message || 'สร้างโพสต์ไม่สำเร็จ ลองอีกครั้ง', 'danger');
    }
}

/* ── แคมเปญ (REQ-M4) ── */

/** ผลลัพธ์ที่ใช้เป็นตัวหารของแคมเปญหนึ่ง ตาม metric ที่เลือก (null เมื่อไม่เลือก) */
function campaignDivisor(campaign) {
    if (!campaign.metric) return null;
    const value = Number(campaign[campaign.metric] || 0);
    return value > 0 ? value : 0;
}

/** ต้นทุนต่อผล = ใช้จริง ÷ ผลที่เลือก ตัวหาร 0 หรือไม่เลือกผล แสดง "—" (ตามสเปก) */
function campaignCostPerResult(campaign) {
    const spent = Number(campaign.spent || 0);
    const divisor = campaignDivisor(campaign);
    if (divisor === null || divisor === 0 || spent <= 0) return null;
    return spent / divisor;
}

/** วาดรายการแคมเปญทั้งหมด ใช้เกินงบขึ้นสีเตือน ต้นทุนต่อผลเป็นตัวหารที่เลือกไว้ */
function renderCampaigns() {
    if (!isMarketingProject() || isShareGuest()) return;
    const campaigns = projectCampaigns();
    const list = document.getElementById('campaignList');
    const empty = document.getElementById('campaignsEmpty');
    const addBtn = document.getElementById('btnAddCampaign');
    if (addBtn) addBtn.hidden = !isProjectAdmin();
    if (empty) empty.hidden = campaigns.length > 0 || !isProjectAdmin();
    if (!list) return;

    list.innerHTML = campaigns.map(campaign => {
        const budget = campaign.budget === null ? null : Number(campaign.budget);
        const spent = campaign.spent === null ? null : Number(campaign.spent);
        const over = budget !== null && spent !== null && spent > budget;
        const ratio = budget !== null && budget > 0 && spent !== null ? Math.min(spent / budget * 100, 100) : 0;
        const cost = campaignCostPerResult(campaign);
        const metricLabel = campaign.metric ? CAMPAIGN_METRIC_LABEL[campaign.metric] : null;
        const divisorValue = campaignDivisor(campaign);
        const divisorText = campaign.metric && divisorValue !== null
            ? Number(divisorValue).toLocaleString('th-TH') : '0';

        return '<div class="camp-card" data-id="' + Number(campaign.id) + '">'
            + '<div class="camp-top"><h4>' + escHtml(campaign.name) + '</h4>'
            + (isProjectAdmin()
                ? '<span class="camp-actions">'
                    + '<button type="button" class="icon-btn sm" data-act="openCampaignModal" data-args="[' + Number(campaign.id) + ']" aria-label="แก้ไขแคมเปญ: ' + escHtml(campaign.name) + '"><svg class="icon" aria-hidden="true"><use href="#i-edit"/></svg></button>'
                    + '<button type="button" class="icon-btn sm danger" data-act="deleteCampaign" data-args="[' + Number(campaign.id) + ']" aria-label="ลบแคมเปญ: ' + escHtml(campaign.name) + '"><svg class="icon" aria-hidden="true"><use href="#i-trash"/></svg></button>'
                    + '</span>'
                : '')
            + '</div>'
            + (campaign.goal ? '<p class="camp-goal">' + escHtml(campaign.goal) + '</p>' : '')
            + (campaign.start_date || campaign.end_date
                ? '<p class="camp-dates">'
                    + (campaign.start_date ? escHtml(formatDate(campaign.start_date)) : '?')
                    + ' – '
                    + (campaign.end_date ? escHtml(formatDate(campaign.end_date)) : '?')
                    + '</p>'
                : '')
            + '<div class="camp-nums">'
            + '<div><b>' + (budget === null ? '—' : Number(budget).toLocaleString('th-TH', { minimumFractionDigits: 2, maximumFractionDigits: 2 })) + '</b><span>งบ (บาท)</span></div>'
            + '<div' + (over ? ' class="over"' : '') + '><b>' + (spent === null ? '—' : Number(spent).toLocaleString('th-TH', { minimumFractionDigits: 2, maximumFractionDigits: 2 })) + '</b><span>ใช้จริง (บาท)</span></div>'
            + '<div><b>' + escHtml(metricLabel ? divisorText : '—') + '</b><span>' + escHtml(metricLabel || 'ผลที่เลือก') + '</span></div>'
            + '<div><b>' + (cost === null ? '—' : escHtml(Number(cost).toLocaleString('th-TH', { minimumFractionDigits: 2, maximumFractionDigits: 2 }))) + '</b><span>ต้นทุน/ผล</span></div>'
            + '</div>'
            + (budget !== null ? '<div class="camp-bar' + (over ? ' over' : '') + '"><i style="width:' + ratio + '%"></i></div>' : '')
            + '<p class="camp-cost">โพสต์ที่ผูก ' + Number(campaign.post_count || 0) + ' โพสต์ · ยอดเห็น '
                + Number(campaign.seen || 0).toLocaleString('th-TH') + ' · คลิก '
                + Number(campaign.clicks || 0).toLocaleString('th-TH') + ' · ลูกค้าเป้าหมาย '
                + Number(campaign.leads || 0).toLocaleString('th-TH') + ' · ยอดขาย '
                + Number(campaign.sales || 0).toLocaleString('th-TH', { minimumFractionDigits: 2, maximumFractionDigits: 2 })
                + (budget !== null && over ? ' · ใช้เกินงบ' : '')
                + (campaign.metric && divisorValue === 0 ? ' · ' + escHtml(CAMPAIGN_METRIC_LABEL[campaign.metric]) + 'ยังเป็น 0 ต้นทุนต่อผลจึงแสดง "—"' : '')
                + '</p>'
            + '</div>';
    }).join('');
}

/** เปิดกล่องแคมเปญ (สร้างเมื่อ id = 0 หรือแก้) เติมค่าเดิมเมื่อแก้ */
function openCampaignModal(id) {
    if (!isProjectAdmin()) return;
    const campaign = Number(id) > 0 ? projectCampaigns().find(item => Number(item.id) === Number(id)) : null;
    document.getElementById('campaignId').value = campaign ? Number(campaign.id) : 0;
    document.getElementById('campaignName').value = campaign ? campaign.name : '';
    document.getElementById('campaignGoal').value = campaign && campaign.goal ? campaign.goal : '';
    document.getElementById('campaignStart').value = campaign && campaign.start_date ? campaign.start_date : '';
    document.getElementById('campaignEnd').value = campaign && campaign.end_date ? campaign.end_date : '';
    document.getElementById('campaignBudget').value = campaign && campaign.budget !== null ? campaign.budget : '';
    document.getElementById('campaignSpent').value = campaign && campaign.spent !== null ? campaign.spent : '';
    document.getElementById('campaignMetric').value = campaign && campaign.metric ? campaign.metric : '';
    document.getElementById('campaignSeen').value = campaign ? campaign.seen : '';
    document.getElementById('campaignClicks').value = campaign ? campaign.clicks : '';
    document.getElementById('campaignLeads').value = campaign ? campaign.leads : '';
    document.getElementById('campaignSales').value = campaign && campaign.sales !== null ? campaign.sales : '';
    document.getElementById('campaignTitle').textContent = campaign ? 'แก้ไขแคมเปญ' : 'สร้างแคมเปญ';
    formErrorLine('campaignError', '');
    openModal('campaignModal');
    document.getElementById('campaignName').focus();
}

/** ส่งแคมเปญใหม่หรือการแก้ ผลลัพธ์ส่งทั้งชุดเสมอ (แทนค่าทั้งแถว) */
async function submitCampaign(e) {
    e.preventDefault();
    if (!isProjectAdmin() || !activeProjectId) return;
    const id = parseInt(document.getElementById('campaignId').value, 10);
    const name = document.getElementById('campaignName').value.trim();
    if (!name) { formErrorLine('campaignError', 'ตั้งชื่อแคมเปญก่อน'); document.getElementById('campaignName').focus(); return; }

    const payload = {
        name,
        goal: document.getElementById('campaignGoal').value.trim(),
        start_date: document.getElementById('campaignStart').value,
        end_date: document.getElementById('campaignEnd').value,
        budget: document.getElementById('campaignBudget').value.trim() === '' ? null : document.getElementById('campaignBudget').value.trim(),
        spent: document.getElementById('campaignSpent').value.trim() === '' ? null : document.getElementById('campaignSpent').value.trim(),
        metric: document.getElementById('campaignMetric').value || null,
        results: {
            seen: document.getElementById('campaignSeen').value.trim() === '' ? 0 : Number(document.getElementById('campaignSeen').value),
            clicks: document.getElementById('campaignClicks').value.trim() === '' ? 0 : Number(document.getElementById('campaignClicks').value),
            leads: document.getElementById('campaignLeads').value.trim() === '' ? 0 : Number(document.getElementById('campaignLeads').value),
            sales: document.getElementById('campaignSales').value.trim() === '' ? null : document.getElementById('campaignSales').value.trim(),
        },
    };

    try {
        if (id > 0) {
            await apiFetch(BASE_URL + '/api/projects/campaigns/' + id, { method: 'PUT', body: JSON.stringify(payload) });
        } else {
            await apiFetch(BASE_URL + '/api/projects/' + activeProjectId + '/campaigns', { method: 'POST', body: JSON.stringify(payload) });
        }
        closeModal('campaignModal');
        toast(id > 0 ? 'บันทึกแคมเปญแล้ว' : 'สร้างแคมเปญแล้ว');
        await selectProject(activeProjectId);
    } catch (err) {
        formErrorLine('campaignError', err.message || 'บันทึกแคมเปญไม่สำเร็จ ลองอีกครั้ง');
    }
}

/** ลบแคมเปญหลังยืนยัน โพสต์ที่ผูกไว้กลายเป็นไม่ผูกแคมเปญ (ตาม FK ของฐานข้อมูล) */
async function deleteCampaign(id) {
    if (!isProjectAdmin()) return;
    const campaign = projectCampaigns().find(item => Number(item.id) === Number(id));
    if (!campaign) return;
    if (!await confirmAction('ลบแคมเปญ "' + campaign.name + '" แล้วผลลัพธ์ของแคมเปญนี้จะหาย โพสต์ที่ผูกไว้จะไม่ผูกแคมเปญ', 'ลบแคมเปญ', 'ลบแคมเปญนี้?')) return;
    try {
        await apiFetch(BASE_URL + '/api/projects/campaigns/' + Number(id), { method: 'DELETE' });
        toast('ลบแคมเปญแล้ว');
        await selectProject(activeProjectId);
    } catch (err) {
        toast(err.message || 'ลบแคมเปญไม่สำเร็จ', 'danger');
    }
}

/* ── แผงรายละเอียดโพสต์ ── */

/**
 * เติมส่วนการตลาดในแผงรายละเอียด: ช่องทาง วันนัดโพสต์ แคมเปญ และการอนุมัติ
 * เรียกจาก openEditTask เท่านั้น เก็บช่องทางไว้ใน taskChannelIds ส่งพร้อมบันทึก
 */
function renderTaskMarketingExtras(task) {
    const section = document.getElementById('taskMarketingSection');
    if (!section) return;
    if (!isMarketingProject()) {
        section.hidden = true;
        return;
    }
    section.hidden = false;
    taskChannelIds = (task.channel_ids || []).map(Number);
    taskChannelsTouched = false;
    taskCampaignTouched = false;
    scheduleTouched = false;

    renderTaskChannelChips();

    const scheduleInput = document.getElementById('editTaskSchedule');
    if (scheduleInput) {
        scheduleInput.value = task.scheduled_at ? String(task.scheduled_at).slice(0, 16) : '';
        scheduleInput.disabled = !canEditMarketingExtras();
    }

    // แคมเปญ: เจ้าของ/ผู้ดูแลเปลี่ยนได้ (ตารางสิทธิ์: ตั้งค่าโปรเจกต์ งบ) แขกไม่เห็นข้อมูลแคมเปญเลย
    const campaignSelect = document.getElementById('editTaskCampaign');
    const campaignGroup = document.getElementById('editTaskCampaignGroup');
    if (campaignSelect) {
        const current = task.campaign_id == null ? null : Number(task.campaign_id);
        const campaigns = projectCampaigns();
        const currentCampaign = current !== null ? campaigns.find(item => Number(item.id) === current) : null;
        campaignSelect.innerHTML = '<option value="">ไม่ผูกแคมเปญ</option>' + campaigns.map(item =>
            '<option value="' + Number(item.id) + '">' + escHtml(item.name) + '</option>').join('');
        campaignSelect.value = current === null ? '' : String(current);
        campaignSelect.disabled = !isProjectAdmin();
        campaignGroup.hidden = isShareGuest();
    }

    renderApprovalArea(task);
}

/** วาดชิปช่องทางของโพสต์ในแผง พร้อมรายการที่ยังไม่ได้เลือกให้เพิ่มได้ */
function renderTaskChannelChips() {
    const list = document.getElementById('taskChannelsList');
    if (!list) return;
    // ช่องทางที่ถูกใครลบไปขณะแผงเปิดอยู่: ตัดออกจากชุดที่จะบันทึกด้วย ไม่งั้นบันทึกโดน 404 ทั้งอัน
    taskChannelIds = taskChannelIds.filter(id => channelName(id) !== null);
    list.innerHTML = taskChannelIds.length
        ? taskChannelIds.map(id => {
            const name = channelName(id);
            if (name === null) return '';
            return '<span class="comp-chip">' + escHtml(name)
                + (canEditMarketingExtras()
                    ? '<button type="button" class="icon-btn sm" data-act="removeTaskChannel" data-args="[' + Number(id) + ']" aria-label="เอาช่องทางออก: ' + escHtml(name) + '">×</button>'
                    : '')
                + '</span>';
        }).join('')
        : '<p class="proj-note">ยังไม่มีช่องทาง เลือกอย่างน้อยหนึ่งช่องทางให้โพสต์ขึ้นสีบนปฏิทิน</p>';

    const pick = document.getElementById('taskChannelsPick');
    if (pick) {
        const rest = projectChannels().filter(channel => !taskChannelIds.includes(Number(channel.id)));
        pick.innerHTML = rest.map(channel =>
            '<option value="' + Number(channel.id) + '">' + escHtml(channel.name) + '</option>').join('');
        pick.hidden = !rest.length || !canEditMarketingExtras();
    }
    const form = document.getElementById('taskChannelsForm');
    if (form) form.hidden = !canEditMarketingExtras() || !projectChannels().length;
}

/** จำว่าผู้ใช้แก้วันนัดโพสต์เอง บันทึกงานจึงส่งค่านี้ (ไม่ส่ง = ไม่แตะ) */
function markScheduleTouched() {
    scheduleTouched = true;
}

/** เพิ่มช่องทางที่เลือกจากช่องลงในชุดที่จะบันทึก (ยังไม่เขียนฐานข้อมูล) */
function addTaskChannel() {
    if (!canEditMarketingExtras()) return;
    const pick = document.getElementById('taskChannelsPick');
    if (!pick || !pick.value) return;
    const id = Number(pick.value);
    if (!taskChannelIds.includes(id)) taskChannelIds.push(id);
    taskChannelsTouched = true;
    renderTaskChannelChips();
}

/** เอาช่องทางหนึ่งออกจากชุดที่จะบันทึก (ยังไม่เขียนฐานข้อมูล) */
function removeTaskChannel(id) {
    if (!canEditMarketingExtras()) return;
    taskChannelIds = taskChannelIds.filter(picked => picked !== Number(id));
    taskChannelsTouched = true;
    renderTaskChannelChips();
}

/**
 * วาดส่วนอนุมัติในแผง: สถานะปัจจุบัน ปุ่มที่บทบาทนี้กดได้ และเหตุผลขอแก้เดิม
 * สมาชิก: ส่งขออนุมัติได้ · เจ้าของ/ผู้ดูแล: อนุมัติ ขอแก้ · แขกและผู้ดู: อ่านอย่างเดียว
 */
function renderApprovalArea(task) {
    const section = document.getElementById('taskApprovalSection');
    if (!section) return;
    if (!isMarketingProject() || isShareGuest()) {
        section.hidden = true;
        return;
    }
    section.hidden = false;

    const state = task.approval_state || 'none';
    const stateEl = document.getElementById('taskApprovalState');
    const actions = document.getElementById('taskApprovalActions');
    const noteGroup = document.getElementById('taskApprovalNoteGroup');
    const editable = canEditMarketingExtras();
    const admin = isProjectAdmin();

    const stateWords = {
        none: 'ยังไม่ส่งขออนุมัติ',
        pending: 'รออนุมัติจากเจ้าของหรือผู้ดูแล',
        approved: 'ได้รับอนุมัติแล้ว ย้ายไปขั้น "โพสต์แล้ว" ได้',
        changes_requested: 'ถูกขอแก้ แก้แล้วส่งขออนุมัติใหม่ได้',
    };
    if (stateEl) {
        stateEl.textContent = stateWords[state] || '';
        const note = task.approval_note;
        stateEl.textContent += note ? ' · เหตุผล: ' + note : '';
    }
    if (noteGroup) noteGroup.hidden = true;

    if (!actions) return;
    let html = '';
    if (editable && (state === 'none' || state === 'changes_requested')) {
        html += '<button type="button" class="btn btn-sm btn-primary" data-act="submitPostForApproval">ส่งขออนุมัติ</button>';
    }
    if (admin && state === 'pending') {
        html += '<button type="button" class="btn btn-sm btn-primary" data-act="approvePostNow">อนุมัติ</button>'
            + '<button type="button" class="btn btn-sm" data-act="showApprovalNoteForm">ขอแก้…</button>';
    }
    if (html === '') html = '<span class="proj-note">ไม่มีปุ่มที่กดได้ในสถานะนี้</span>';
    actions.innerHTML = html;
}

/** แสดงช่องพิมพ์เหตุผลก่อนกด "ส่งขอแก้" */
function showApprovalNoteForm() {
    const noteGroup = document.getElementById('taskApprovalNoteGroup');
    if (!noteGroup) return;
    noteGroup.hidden = false;
    document.getElementById('taskApprovalNote').focus();
}

/** ยิงคำขอเปลี่ยนสถานะอนุมัติแล้วโหลดโปรเจกต์ใหม่พร้อมเปิดแผงงานเดิมต่อ */
async function postApprovalAction(action, note) {
    const taskId = parseInt(document.getElementById('editTaskId') ? document.getElementById('editTaskId').value : '', 10);
    if (!taskId) return;
    const errorEl = document.getElementById('taskApprovalError');
    const body = { action };
    if (note !== undefined) body.note = note;
    try {
        await apiFetch(BASE_URL + '/api/projects/tasks/' + taskId + '/approval', { method: 'POST', body: JSON.stringify(body) });
        const words = { submit: 'ส่งโพสต์ขออนุมัติแล้ว', approve: 'อนุมัติโพสต์แล้ว', changes: 'ส่งขอแก้แล้ว' };
        toast(words[action] || 'บันทึกแล้ว', 'success');
        await selectProject(activeProjectId);
        await refreshProjectList();
        openEditTask(taskId);
    } catch (err) {
        if (errorEl) {
            errorEl.textContent = err.message || 'ทำรายการไม่สำเร็จ ลองอีกครั้ง';
            errorEl.hidden = false;
        } else {
            toast(err.message || 'ทำรายการไม่สำเร็จ', 'danger');
        }
    }
}

/** สมาชิกขึ้นไป: ส่งโพสต์ขออนุมัติ */
function submitPostForApproval() {
    if (!canEditMarketingExtras()) return;
    postApprovalAction('submit');
}

/** เจ้าของ/ผู้ดูแล: อนุมัติโพสต์ โพสต์จึงย้ายไป "โพสต์แล้ว" ได้ */
function approvePostNow() {
    if (!isProjectAdmin()) return;
    postApprovalAction('approve');
}

/** เจ้าของ/ผู้ดูแล: ขอแก้โพสต์พร้อมเหตุผล ผู้ส่งได้แจ้งเตือน */
function requestPostChanges() {
    if (!isProjectAdmin()) return;
    const note = document.getElementById('taskApprovalNote').value.trim();
    if (!note) {
        const errorEl = document.getElementById('taskApprovalError');
        if (errorEl) {
            errorEl.textContent = 'กรุณาระบุเหตุผลของการขอแก้';
            errorEl.hidden = false;
        }
        document.getElementById('taskApprovalNote').focus();
        return;
    }
    postApprovalAction('changes', note);
}

/**
 * ข้อมูลการตลาดที่จะส่งพร้อมปุ่ม "บันทึกงาน" (แผงโพสต์)
 * ช่องทางส่งเฉพาะเมื่อเพิ่ม/เอาออกเอง แคมเปญส่งเฉพาะเมื่อเปลี่ยนเอง
 * วันนัดโพสต์ส่งเสมอเมื่อช่องว่าง ค่าว่างคือยังไม่ลงวัน
 *
 * @returns {object} ชุดย่อยของ payload ที่จะส่งเข้า PUT ของงาน
 */
function collectMarketingPayload() {
    if (!isMarketingProject()) return {};
    const payload = {};
    const editable = canEditMarketingExtras();
    if (editable && taskChannelsTouched) {
        payload.channel_ids = taskChannelIds.filter(id => channelName(id) !== null);
    }
    // วันนัดโพสต์ส่งเฉพาะเมื่อแก้ในแผงนี้เอง คนอื่นลากปฏิทินไปขณะแผงเปิดอยู่จึงไม่ถูกทับ
    if (editable && scheduleTouched) {
        const scheduleInput = document.getElementById('editTaskSchedule');
        if (scheduleInput) payload.scheduled_at = scheduleInput.value;
    }
    if (taskCampaignTouched && isProjectAdmin()) {
        const campaignSelect = document.getElementById('editTaskCampaign');
        if (campaignSelect) payload.campaign_id = campaignSelect.value ? Number(campaignSelect.value) : null;
    }
    return payload;
}

/* ── ต่อเข้ากับการวาดหน้า: ปฏิทินคอนเทนต์กับแคมเปญวาดพร้อมมุมมองอื่น ── */
document.addEventListener('DOMContentLoaded', () => {
    initContentCalendarDrag();
});
