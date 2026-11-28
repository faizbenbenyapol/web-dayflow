/* =====================================================
   projects.js — projects and the open project's board

   The list of projects and the one that is open. The board, the team, the
   public link and the chat are in projects-board.js, projects-team.js and
   projects-share.js, which share the state declared here.
===================================================== */

let allProjects = [];
let activeProjectId = null;
let activeProjectData = null;     // the open project: tasks, activity, summary
let projectMembers = [];
let currentCalendarDate = new Date();
let currentChecklist = [];        // the checklist of the task being edited
let chatPollTimer = null;
let sortableInstances = [];

const STATUS_LABEL = { 'Planning': 'วางแผน', 'In Progress': 'กำลังทำ', 'Review': 'รอตรวจ', 'Completed': 'เสร็จแล้ว' };
const PRIORITY_LABEL = { 'Low': 'ต่ำ', 'Medium': 'ปานกลาง', 'High': 'สูง', 'Critical': 'วิกฤต' };
const PROJECT_TYPE_LABEL = {
    'general': 'ทั่วไป',
    'software': 'พัฒนาซอฟต์แวร์',
    'marketing': 'การตลาดและคอนเทนต์',
    'finance': 'บัญชีและการเงิน',
};
const PROJECT_TYPE_EAR = {
    'general': 'ทั่วไป',
    'software': 'ซอฟต์แวร์',
    'marketing': 'การตลาด',
    'finance': 'บัญชี',
};
const THAI_MONTHS = ['มกราคม', 'กุมภาพันธ์', 'มีนาคม', 'เมษายน', 'พฤษภาคม', 'มิถุนายน',
    'กรกฎาคม', 'สิงหาคม', 'กันยายน', 'ตุลาคม', 'พฤศจิกายน', 'ธันวาคม'];

document.addEventListener('DOMContentLoaded', async function () {
    const params = new URLSearchParams(window.location.search);
    const projectParam = params.get('project');
    if (projectParam && /^\d+$/.test(projectParam)) activeProjectId = parseInt(projectParam, 10);

    await loadProjects();
    initSortable();

    // ลิงก์จากการแจ้งเตือนหรือที่คัดลอกไว้: ?project=&task= เปิดแผงรายละเอียดของงานนั้นเลย
    const taskParam = params.get('task');
    if (taskParam && /^\d+$/.test(taskParam) && typeof openEditTask === 'function') {
        openEditTask(parseInt(taskParam, 10));
    }
    renderCalendar();

    // A chat nobody is looking at is not worth asking the server about every few seconds.
    document.addEventListener('visibilitychange', () => {
        if (document.hidden) stopChatPolling();
        else if (activeProjectId) startChatPolling();
    });
});

/**
 * ลบ ?project= ออกจาก URL เมื่อเปิดโปรเจกต์อื่นที่ไม่ใช่ตัวใน URL
 * ไม่งั้นรีเฟรชหรือคัดลอกลิงก์แล้วจะเด้งกลับไปโปรเจกต์เดิม ใช้ replaceState จึงไม่เพิ่มประวัติให้ปุ่มย้อนกลับ
 */
function forgetProjectParam(projectId) {
    const url = new URL(window.location.href);
    const param = url.searchParams.get('project');
    if (param === null || param === String(projectId)) return;
    url.searchParams.delete('project');
    history.replaceState(history.state, '', url);
}

function show(id, visible) {
    const el = document.getElementById(id);
    if (el) el.hidden = !visible;
}

function formErrorLine(id, message) {
    const line = document.getElementById(id);
    line.textContent = message;
    line.hidden = message === '';
}

/* ── The list ── */
async function loadProjects() {
    const grid = document.getElementById('projectsGrid');
    try {
        const data = await apiFetch(BASE_URL + '/api/projects');
        allProjects = data.projects || [];
        grid.removeAttribute('aria-busy');
        filterProjects();

        if (allProjects.length > 0) {
            let selectId = activeProjectId;
            if (!selectId && ACTIVE_PROJECT_ID_OVERRIDE && allProjects.some(p => p.id === ACTIVE_PROJECT_ID_OVERRIDE)) {
                selectId = ACTIVE_PROJECT_ID_OVERRIDE;
            }
            if (!selectId || !allProjects.some(p => p.id === selectId)) selectId = allProjects[0].id;
            await selectProject(selectId);
        } else {
            activeProjectId = null;
            stopChatPolling();
            ['kanbanBoardSection', 'aiSummaryCardWrap', 'analyticsWidgetCard', 'activityWidgetCard', 'chatWidgetCard', 'smartWarningBanner']
                .forEach(id => show(id, false));
            show('projectsEmptyState', true);
        }
    } catch {
        grid.removeAttribute('aria-busy');
        document.getElementById('projectsTally').textContent = 'โหลดโปรเจคไม่ได้';
        grid.innerHTML = '<div class="alert alert-danger" role="alert">โหลดโปรเจคไม่สำเร็จ ตรวจการเชื่อมต่อแล้วลองใหม่ '
            + '<button type="button" class="btn btn-sm" data-act="loadProjects">ลองอีกครั้ง</button></div>';
    }
}

/** "เกินกำหนด 3 วัน", "ส่งวันนี้", "เหลือ 5 วัน", or nothing for a project with no date. */
function dueWords(dueDate) {
    if (!dueDate) return { text: 'ไม่มีกำหนดส่ง', cls: '' };
    const days = daysUntil(dueDate);
    if (days === null) return { text: formatDate(dueDate), cls: '' };
    if (days < 0) return { text: 'เกินกำหนด ' + Math.abs(days) + ' วัน', cls: 'late' };
    if (days === 0) return { text: 'ส่งวันนี้', cls: 'soon' };
    return { text: 'เหลือ ' + days + ' วัน', cls: '' };
}

/** วาดแถวโปรเจคหนึ่งแถว: ชื่อ ประเภท คำอธิบาย สถานะ ความสำคัญ วันส่ง และเปอร์เซ็นต์ */
function projectRow(p) {
    const total = parseInt(p.total_tasks || 0, 10);
    const done = parseInt(p.completed_tasks || 0, 10);
    const percent = total > 0 ? Math.round(done / total * 100) : 0;
    const due = dueWords(p.due_date);
    const name = escHtml(p.name);
    const current = p.id === activeProjectId;
    const type = p.type || 'general';

    return '<li><button type="button" class="proj-row" data-ptype="' + escHtml(type) + '" data-priority="' + escHtml(p.priority.toLowerCase()) + '" aria-pressed="' + current + '" data-act="selectProject" data-args="[' + p.id + ']">'
        + '<span class="proj-row-main"><span class="proj-row-name">' + name + '</span>'
        + '<span class="proj-row-type">' + escHtml(PROJECT_TYPE_LABEL[type] || PROJECT_TYPE_LABEL.general) + '</span>'
        + '<span class="proj-row-desc">' + (p.description ? escHtml(p.description) : 'ไม่มีคำอธิบาย') + '</span></span>'
        + '<span class="proj-row-status">' + escHtml(STATUS_LABEL[p.status] || p.status) + '</span>'
        + '<span class="proj-row-priority">' + escHtml(PRIORITY_LABEL[p.priority] || p.priority) + '</span>'
        + '<span class="proj-row-due ' + due.cls + '">' + escHtml(due.text) + '</span>'
        + '<span class="proj-row-progress"><span class="progress" aria-hidden="true"><span class="progress-bar" style="--v:' + percent + '%"></span></span>'
        + '<span class="proj-row-pct">' + percent + '%<span class="sr-only"> เสร็จ</span></span></span>'
        + '</button></li>';
}

function renderProjectsList(list) {
    const grid = document.getElementById('projectsGrid');
    document.getElementById('projectsTally').textContent = allProjects.length
        ? (list.length === allProjects.length ? allProjects.length + ' โปรเจค' : 'แสดง ' + list.length + ' จาก ' + allProjects.length + ' โปรเจค')
        : 'ยังไม่มีโปรเจค';

    if (!allProjects.length) { grid.innerHTML = ''; return; }
    show('projectsEmptyState', false);

    if (!list.length) {
        grid.innerHTML = '<div class="empty-state"><p class="empty-state-text">ไม่พบโปรเจคที่ตรงกับตัวกรอง</p>'
            + '<button type="button" class="btn btn-sm" data-act="clearProjectFilters">ล้างตัวกรอง</button></div>';
        return;
    }
    grid.innerHTML = '<ul class="ruled-list">' + list.map(projectRow).join('') + '</ul>';
}

/** ล้างช่องค้นหาและตัวกรองทั้งหมด แล้ววาดรายการใหม่ */
function clearProjectFilters() {
    document.getElementById('projectSearch').value = '';
    document.getElementById('projectTypeFilter').value = '';
    document.getElementById('projectStatusFilter').value = '';
    document.getElementById('projectPriorityFilter').value = '';
    filterProjects();
}

/** กรองและเรียงรายการโปรเจคจากช่องค้นหาและตัวกรอง แล้ววาดรายการใหม่ */
function filterProjects() {
    const q = document.getElementById('projectSearch').value.trim().toLowerCase();
    const type = document.getElementById('projectTypeFilter').value;
    const status = document.getElementById('projectStatusFilter').value;
    const priority = document.getElementById('projectPriorityFilter').value;
    const sort = document.getElementById('projectSort').value;

    const list = allProjects.filter(p =>
        (p.name.toLowerCase().includes(q) || (p.description && p.description.toLowerCase().includes(q)))
        && (!type || p.type === type)
        && (!status || p.status === status)
        && (!priority || p.priority === priority));

    if (sort === 'priority') {
        const order = { 'Critical': 1, 'High': 2, 'Medium': 3, 'Low': 4 };
        list.sort((a, b) => order[a.priority] - order[b.priority]);
    } else if (sort === 'due_date') {
        list.sort((a, b) => (a.due_date ? new Date(a.due_date) : Infinity) - (b.due_date ? new Date(b.due_date) : Infinity));
    } else if (sort === 'name') {
        list.sort((a, b) => a.name.localeCompare(b.name, 'th'));
    }
    renderProjectsList(list);
}

/** After a change, the list's counts and progress bars are read again. */
async function refreshProjectList() {
    const data = await apiFetch(BASE_URL + '/api/projects');
    allProjects = data.projects || [];
    filterProjects();
}

/* ── Opening a project ── */
/**
 * คำเรียกบทบาทของผู้ใช้ในโปรเจค
 * รับข้อมูลโปรเจค (is_owner, user_role) คืนคำไทยสำหรับบรรทัด "คุณเป็น …"
 */
function roleWords(project) {
    if (project.is_owner) return 'เจ้าของ';
    return { 'Admin': 'ผู้ดูแล', 'Editor': 'สมาชิก', 'Viewer': 'ดูอย่างเดียว' }[project.user_role] || 'สมาชิก';
}

/**
 * เปิดโปรเจค: โหลดงาน คอลัมน์ และสิทธิ์ แล้ววาดหัวบอร์ด ตัวเลข และแชท
 * เก็บผลไว้ใน activeProjectData ให้ไฟล์อื่นใช้ต่อ
 */
async function selectProject(projectId) {
    activeProjectId = projectId;
    stopChatPolling();
    forgetProjectParam(projectId);

    try {
        const data = await apiFetch(BASE_URL + '/api/projects/' + projectId + '/tasks');
        activeProjectData = data;
        // ข้อมูลบัญชีของโปรเจกต์บัญชีและการเงิน (projects-finance.js, P3)
        if (typeof loadFinanceData === 'function') await loadFinanceData();
        const project = data.project;
        const type = project.type || 'general';
        document.getElementById('activeProjectTitle').textContent = project.name;
        document.getElementById('activeProjectHead').dataset.ptype = type;
        document.getElementById('activeProjectEar').textContent = PROJECT_TYPE_EAR[type] || PROJECT_TYPE_EAR.general;
        document.getElementById('activeProjectRole').textContent = roleWords(project);

        // "แก้ไข" is for the owner and admins; deleting the project is the owner's alone.
        show('btnEditProject', !!data.project.is_owner || data.project.user_role === 'Admin');
        show('btnDeleteProject', !!data.project.is_owner);

        await loadProjectMembers(true);

        ['kanbanBoardSection', 'aiSummaryCardWrap', 'analyticsWidgetCard', 'activityWidgetCard', 'chatWidgetCard']
            .forEach(id => show(id, true));
        show('projectsEmptyState', false);

        const guestBox = document.getElementById('guestRenameContainer');
        if (CURRENT_GUEST_NAME && guestBox) {
            guestBox.hidden = false;
            document.getElementById('lblGuestName').textContent = 'คุณ: ' + CURRENT_GUEST_NAME;
        }

        renderBoardColumns();
        loadTaskView();               // the shared filter, then the board, the list and the calendar
        updateAnalyticsCharts();
        renderActivityFeed();
        renderAiInsights();
        renderCalendar();
        filterProjects();
        renderSettingsPanel();

        await fetchChatMessages();
        startChatPolling();
    } catch {
        toast('โหลดโปรเจคที่เลือกไม่สำเร็จ', 'danger');
    }
}

function startChatPolling() {
    stopChatPolling();
    chatPollTimer = setInterval(fetchChatMessages, 3000);
}

function stopChatPolling() {
    if (chatPollTimer) { clearInterval(chatPollTimer); chatPollTimer = null; }
}

/* ── The calendar ── */
function renderCalendar() {
    const grid = document.getElementById('miniCalendarGrid');
    const title = document.getElementById('calendarMonthTitle');
    if (!grid || !title) return;

    const year = currentCalendarDate.getFullYear();
    const month = currentCalendarDate.getMonth();
    title.textContent = THAI_MONTHS[month] + ' ' + (year + 543);

    // The days that have something due: every project, and the open project's tasks.
    const deadlines = new Set();
    allProjects.forEach(p => { if (p.due_date) deadlines.add(p.due_date); });
    if (activeProjectData && activeProjectData.tasks) {
        activeProjectData.tasks.forEach(t => { if (t.due_date) deadlines.add(t.due_date); });
    }

    const firstDay = new Date(year, month, 1).getDay();
    const totalDays = new Date(year, month + 1, 0).getDate();
    const prevTotal = new Date(year, month, 0).getDate();
    const today = new Date();

    let html = ['อา', 'จ', 'อ', 'พ', 'พฤ', 'ศ', 'ส'].map(d => '<div class="mini-cal-day-label" aria-hidden="true">' + d + '</div>').join('');
    for (let i = firstDay; i > 0; i--) html += '<div class="mini-cal-cell other-month" aria-hidden="true">' + (prevTotal - i + 1) + '</div>';

    for (let i = 1; i <= totalDays; i++) {
        const key = year + '-' + String(month + 1).padStart(2, '0') + '-' + String(i).padStart(2, '0');
        const isToday = today.getFullYear() === year && today.getMonth() === month && today.getDate() === i;
        const has = deadlines.has(key);
        html += '<div class="mini-cal-cell' + (isToday ? ' cal-today' : '') + (has ? ' has-deadline' : '') + '"'
            + (isToday ? ' aria-current="date"' : '') + '>' + i
            + (has ? '<span class="sr-only"> มีกำหนดส่ง</span>' : '') + '</div>';
    }

    const filled = firstDay + totalDays;
    for (let i = 1; i <= 42 - filled; i++) html += '<div class="mini-cal-cell other-month" aria-hidden="true">' + i + '</div>';
    grid.innerHTML = html;
}

function navCalendar(direction) {
    currentCalendarDate.setMonth(currentCalendarDate.getMonth() + direction);
    renderCalendar();
}

/* ── Figures ── */
/**
 * วาดตัวเลขความคืบหน้า แถบสัดส่วน และคำอธิบายใต้แถบ
 * นับงานที่อยู่ในคอลัมน์กลุ่ม done เป็นงานเสร็จ และแสดงคอลัมน์จริงของโปรเจค
 */
function updateAnalyticsCharts() {
    const tasks = activeProjectData.tasks || [];
    const done = tasks.filter(isDoneTask).length;
    const percent = tasks.length > 0 ? Math.round(done / tasks.length * 100) : 0;

    document.getElementById('statCompletedTasks').textContent = done;
    document.getElementById('statRemainingTasks').textContent = tasks.length - done;
    document.getElementById('statProductivity').textContent = percent + '%';

    const counts = projectColumns().map(column => ({
        column,
        n: tasks.filter(t => Number(t.column_id) === Number(column.id)).length,
    }));

    // One bar split by column, and the same figures as words.
    const bar = document.getElementById('projectStatusBar');
    bar.innerHTML = tasks.length
        ? counts.filter(row => row.n > 0).map(row =>
            '<span class="seg" data-g="' + escHtml(row.column.grp) + '" style="--w:' + (row.n / tasks.length * 100) + '%"></span>').join('')
        : '';
    bar.classList.toggle('empty', !tasks.length);

    document.getElementById('projectStatusLegend').innerHTML = tasks.length
        ? counts.map(row =>
            '<li data-g="' + escHtml(row.column.grp) + '"><span class="key" aria-hidden="true"></span>' + escHtml(row.column.name) + ' <strong>' + row.n + '</strong></li>').join('')
        : '<li class="proj-note">ยังไม่มีงานในบอร์ด</li>';
}

function renderActivityFeed() {
    const list = document.getElementById('projectActivityList');
    const acts = activeProjectData.activities || [];
    list.innerHTML = acts.length
        ? acts.map(a => '<li class="activity-feed-item"><span class="activity-item-text">' + escHtml(a.action) + '</span>'
            + '<span class="activity-item-time">' + escHtml(chatTime(a.created_at)) + '</span></li>').join('')
        : '<li class="proj-note">ยังไม่มีกิจกรรมที่บันทึกไว้</li>';
}

/** The summary is worked out on the server from task counts, priorities and dates; it is not AI. */
function renderAiInsights() {
    const ai = activeProjectData.ai;
    if (!ai) return;

    document.getElementById('aiInsightText').textContent = ai.insight;
    const warnBox = document.getElementById('aiWarningBox');
    warnBox.textContent = ai.warning || '';
    warnBox.hidden = !ai.warning;

    const urgent = ai.warning && (ai.status === 'warning' || ai.status === 'danger');
    document.getElementById('smartWarningText').textContent = urgent ? 'โปรเจคนี้ต้องดูด่วน: ' + ai.insight : '';
    show('smartWarningBanner', !!urgent);
}

/* ── New and edit ── */
/**
 * แสดงขั้นของแบบฟอร์มสร้างโปรเจค
 * รับเลขขั้น (1 หรือ 2) แล้วซ่อน/แสดงเนื้อหาและปุ่มท้ายของขั้นนั้น
 */
function showCreateStep(step) {
    document.getElementById('createProjectStep1').hidden = step !== 1;
    document.getElementById('createProjectStep2').hidden = step !== 2;
    document.getElementById('createProjectFooter1').hidden = step !== 1;
    document.getElementById('createProjectFooter2').hidden = step !== 2;
}

/** คืนค่ารหัสประเภทที่เลือกในการ์ดขั้น 1 (ค่าเริ่มต้น general) */
function selectedProjectType() {
    const checked = document.querySelector('#createProjectStep1 input[name="ptype"]:checked');
    return checked ? checked.value : 'general';
}

/** ไปขั้น 2: อ่านประเภทที่เลือก แสดงชื่อประเภท แล้วโฟกัสช่องชื่อโปรเจค */
function createStepNext() {
    formErrorLine('newProjError', '');
    const type = selectedProjectType();
    document.getElementById('createStepTypeName').textContent = PROJECT_TYPE_LABEL[type] || PROJECT_TYPE_LABEL.general;
    showCreateStep(2);
    document.getElementById('newProjName').focus();
}

/** กลับไปขั้น 1 เพื่อเปลี่ยนประเภท */
function createStepBack() {
    formErrorLine('newProjError', '');
    showCreateStep(1);
}

/** เปิดกล่องสร้างโปรเจคที่ขั้น 1 เสมอ และล้างค่าเดิม */
function openCreateProjectModal() {
    document.getElementById('createProjectForm').reset();
    formErrorLine('newProjError', '');
    showCreateStep(1);
    document.getElementById('createStepTypeName').textContent = PROJECT_TYPE_LABEL.general;
    openModal('createProjectModal');
}

/** ส่งโปรเจคใหม่พร้อมประเภทที่เลือกในขั้น 1 แล้วโหลดรายการและเปิดโปรเจค */
async function submitCreateProject(e) {
    e.preventDefault();
    const name = document.getElementById('newProjName').value.trim();
    if (!name) { formErrorLine('newProjError', 'ตั้งชื่อโปรเจคก่อน'); document.getElementById('newProjName').focus(); return; }

    try {
        const res = await apiFetch(BASE_URL + '/api/projects', {
            method: 'POST',
            body: JSON.stringify({
                name,
                description: document.getElementById('newProjDesc').value.trim(),
                type: selectedProjectType(),
                priority: document.getElementById('newProjPriority').value,
                due_date: document.getElementById('newProjDue').value,
            })
        });
        closeModal('createProjectModal');
        toast('สร้างโปรเจคแล้ว');
        activeProjectId = res.id;
        await loadProjects();
    } catch (err) {
        formErrorLine('newProjError', err.message || 'สร้างโปรเจคไม่สำเร็จ ลองอีกครั้ง');
    }
}

function openEditProjectModal() {
    if (!activeProjectData || !activeProjectData.project) return;
    const p = activeProjectData.project;
    document.getElementById('editProjId').value = p.id;
    document.getElementById('editProjName').value = p.name;
    document.getElementById('editProjDesc').value = p.description || '';
    document.getElementById('editProjPriority').value = p.priority;
    document.getElementById('editProjStatus').value = p.status;
    document.getElementById('editProjDue').value = p.due_date || '';
    formErrorLine('editProjError', '');
    openModal('editProjectModal');
}

async function submitEditProject(e) {
    e.preventDefault();
    const id = parseInt(document.getElementById('editProjId').value, 10);
    const name = document.getElementById('editProjName').value.trim();
    if (!name) { formErrorLine('editProjError', 'ตั้งชื่อโปรเจคก่อน'); return; }

    try {
        await apiFetch(BASE_URL + '/api/projects/' + id, {
            method: 'PUT',
            body: JSON.stringify({
                name,
                description: document.getElementById('editProjDesc').value.trim(),
                priority: document.getElementById('editProjPriority').value,
                status: document.getElementById('editProjStatus').value,
                due_date: document.getElementById('editProjDue').value,
            })
        });
        closeModal('editProjectModal');
        toast('บันทึกโปรเจคแล้ว');
        await loadProjects();
        await selectProject(activeProjectId);
    } catch (err) {
        formErrorLine('editProjError', err.message || 'บันทึกไม่สำเร็จ ลองอีกครั้ง');
    }
}

async function deleteActiveProject() {
    if (!activeProjectId) return;
    const name = activeProjectData && activeProjectData.project ? '"' + activeProjectData.project.name + '"' : 'โปรเจคนี้';
    if (!await confirmAction('ลบ ' + name + ' แล้วงานทั้งหมดบนบอร์ด กิจกรรม และแชทจะหายถาวร', 'ลบโปรเจค', 'ลบโปรเจคนี้?')) return;

    try {
        await apiFetch(BASE_URL + '/api/projects/' + activeProjectId, { method: 'DELETE' });
        toast('ลบโปรเจคแล้ว');
        activeProjectId = null;
        await loadProjects();
    } catch {
        toast('ลบโปรเจคไม่สำเร็จ ลองอีกครั้ง', 'danger');
    }
}
