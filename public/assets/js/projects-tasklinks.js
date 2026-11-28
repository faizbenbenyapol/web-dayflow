/* =====================================================
   projects-tasklinks.js — bug fields, components and external links of
   software tasks (REQ-S9, REQ-S10 of projects v2 phase P1).
   Loaded on the projects page after projects-software.js; shares its state.

   The server hides bug details and external links from share-link guests and
   refuses those edits with 403, so this file hides the same things up front:
   a guest sees the severity badge and component chips but no forms.
===================================================== */

/** ชื่อภาษาไทยของความรุนแรง ตรงกับตัวเลือกในหน้าและ ENUM ของ project_tasks.severity */
const SEVERITY_LABEL = { critical: 'วิกฤต', high: 'สูง', medium: 'ปานกลาง', low: 'ต่ำ' };

/** ช่องข้อความบั๊กในแผงรายละเอียด: รหัสช่องในหน้า ↔ ชื่อคอลัมน์ในฐานข้อมูล */
const BUG_INPUT_FIELDS = [
    { id: 'editTaskRepro', key: 'repro_steps' },
    { id: 'editTaskExpected', key: 'expected' },
    { id: 'editTaskActual', key: 'actual' },
    { id: 'editTaskEnvironment', key: 'environment' },
];

/** ส่วนของระบบที่เลือกไว้ของงานในแผง บันทึกพร้อมปุ่ม "บันทึกงาน" */
let taskComponentIds = [];
/** true เมื่อผู้ใช้เพิ่ม/เอาส่วนของระบบออกในแผงนี้เอง ป้องกันส่งชุดเก่าทับของคนอื่น */
let taskComponentsTouched = false;

/** ส่วนของระบบทั้งหมดของโปรเจคที่เปิดอยู่ [{id, name}] */
function projectComponents() {
    return (activeProjectData && activeProjectData.components) || [];
}

/** งานที่เปิดอยู่ในแผงจากรหัสที่อ่านจากฟอร์ม คืน null เมื่อแผงปิดอยู่ */
function panelTask() {
    const id = parseInt(document.getElementById('editTaskId') ? document.getElementById('editTaskId').value : '', 10);
    if (!id) return null;
    return ((activeProjectData && activeProjectData.tasks) || []).find(task => Number(task.id) === id) || null;
}

/** ชื่อส่วนของระบบจากรหัส คืน null เมื่อรหัสไม่มีในโปรเจค (เช่นถูกลบระหว่างเปิดแผง) */
function componentName(id) {
    const found = projectComponents().find(component => Number(component.id) === Number(id));
    return found ? found.name : null;
}

/** true เมื่อเปิดผ่านลิงก์แชร์ (ไม่ใช่บัญชีผู้ใช้) */
function isShareGuest() {
    return !CURRENT_USER_ID;
}

/** true เมื่อคนนี้เขียนข้อมูลบั๊ก ส่วนของระบบ และลิงก์ได้ (สมาชิกขึ้นไป ไม่ใช่แขก) */
function canEditTaskExtras() {
    return !isShareGuest() && !isViewer();
}

/**
 * ป้ายความรุนแรงของบั๊ก วางต่อจากเลขงานบนการ์ดและแถวรายการ
 * ข้อความบอกความรุนแรงเอง จึงแยกแม้ไม่เห็นสี และงานที่ไม่ใช่บั๊กหรือไม่ได้ตั้งค่าคืนสตริงว่าง
 */
function severityBadge(task) {
    if (!task || (task.kind || 'task') !== 'bug' || !task.severity) return '';
    const label = SEVERITY_LABEL[task.severity] || task.severity;
    return '<span class="sev sev-' + escHtml(task.severity) + '" title="ความรุนแรง: ' + escHtml(label) + '">'
        + escHtml(label) + '</span>';
}

/**
 * เติมส่วนข้อมูลบั๊ก ส่วนของระบบ และลิงก์ภายนอกของงานในแผงรายละเอียด
 * เรียกจาก openEditTask เท่านั้น เก็บชุดส่วนของระบบไว้ใน taskComponentIds
 * เพื่อส่งพร้อมปุ่มบันทึก ส่วนลิงก์เพิ่ม/เอาออกทันทีผ่าน API ของตัวเอง
 */
function renderTaskExtras(task) {
    const bugSection = document.getElementById('taskBugSection');
    const componentsSection = document.getElementById('taskComponentsSection');
    const linksSection = document.getElementById('taskLinksSection');
    if (!bugSection || !componentsSection || !linksSection) return;
    if (!isSoftwareProject()) {
        bugSection.hidden = true;
        componentsSection.hidden = true;
        linksSection.hidden = true;
        return;
    }

    taskComponentIds = (task.component_ids || []).map(Number);
    taskComponentsTouched = false;

    // ข้อมูลบั๊ก: แขกลิงก์แชร์ไม่เห็นรายละเอียด (เซิร์ฟเวอร์ไม่ส่งมา) จึงซ่อนทั้งส่วน
    const editable = canEditTaskExtras();
    const bugKind = (task.kind || 'task') === 'bug';
    bugSection.hidden = !bugKind || isShareGuest();
    if (bugKind && !isShareGuest()) {
        document.getElementById('editTaskSeverity').value = task.severity || '';
        BUG_INPUT_FIELDS.forEach(field => {
            document.getElementById(field.id).value = task[field.key] || '';
        });
        BUG_INPUT_FIELDS.forEach(field => {
            document.getElementById(field.id).disabled = !editable;
        });
        document.getElementById('editTaskSeverity').disabled = !editable;
    }

    // ส่วนของระบบไม่อยู่ในรายการที่ D-5 ให้แขกเห็น จึงไม่ส่งให้แขกเลย (ชื่อมักเป็นโครงสร้างภายใน)
    componentsSection.hidden = isShareGuest();
    if (!isShareGuest()) renderTaskComponentChips();

    // ลิงก์ภายนอก: แขกลิงก์แชร์ไม่เห็นเลย (D-5) ผู้ดูอย่างเดียวเห็นแต่ไม่แก้
    linksSection.hidden = isShareGuest();
    if (!isShareGuest()) renderTaskLinkList(task);
}

/** วาดชิปส่วนของระบบของงานที่เปิดอยู่ พร้อมรายการที่ยังไม่ได้เลือกให้เพิ่มได้ */
function renderTaskComponentChips() {
    const list = document.getElementById('taskComponentsList');
    if (!list) return;
    // ส่วนที่ถูกใครลบไปขณะแผงเปิดอยู่: ตัดออกจากชุดที่จะบันทึกด้วย ไม่งั้นการบันทึกโดน 404 ทั้งอัน
    taskComponentIds = taskComponentIds.filter(id => componentName(id) !== null);
    const chips = taskComponentIds.map(id => {
        const name = componentName(id);
        if (name === null) return '';
        return '<span class="comp-chip">' + escHtml(name)
            + (canEditTaskExtras()
                ? '<button type="button" class="icon-btn sm" data-act="removeTaskComponent" data-args="[' + Number(id) + ']" aria-label="เอาส่วนออก: ' + escHtml(name) + '">×</button>'
                : '')
            + '</span>';
    }).join('');
    list.innerHTML = chips || '<p class="proj-note">ยังไม่มีส่วนของระบบ</p>';

    const pick = document.getElementById('taskComponentPick');
    if (pick) {
        const rest = projectComponents().filter(component => !taskComponentIds.includes(Number(component.id)));
        pick.innerHTML = rest.map(component =>
            '<option value="' + Number(component.id) + '">' + escHtml(component.name) + '</option>').join('');
        pick.hidden = !rest.length || !canEditTaskExtras();
    }
    const form = document.getElementById('taskComponentsForm');
    if (form) form.hidden = !canEditTaskExtras() || !projectComponents().length;
    const error = document.getElementById('taskComponentError');
    if (error) error.hidden = true;
}

/** เพิ่มส่วนของระบบที่เลือกจากช่องลงในชุดที่จะบันทึก (ยังไม่เขียนฐานข้อมูล) */
function addTaskComponent() {
    if (!canEditTaskExtras()) return;
    const pick = document.getElementById('taskComponentPick');
    if (!pick || !pick.value) return;
    const id = Number(pick.value);
    if (!taskComponentIds.includes(id)) taskComponentIds.push(id);
    taskComponentsTouched = true;
    renderTaskComponentChips();
}

/** เอาส่วนของระบบหนึ่งออกจากชุดที่จะบันทึก (ยังไม่เขียนฐานข้อมูล) */
function removeTaskComponent(id) {
    if (!canEditTaskExtras()) return;
    taskComponentIds = taskComponentIds.filter(picked => picked !== Number(id));
    taskComponentsTouched = true;
    renderTaskComponentChips();
}

/**
 * ลิงก์ภายนอกของงานที่เปิดอยู่ในแผง: แถว URL พร้อมชื่อ และปุ่มเอาออกของสมาชิก
 * ลิงก์ทั้งหมดของโปรเจคอยู่ใน activeProjectData.links กรองเอาเฉพาะของงานนี้
 */
function renderTaskLinkList(task) {
    const list = document.getElementById('taskLinksList');
    const heading = document.getElementById('taskLinksHeading');
    if (!list || !heading) return;
    const mine = ((activeProjectData && activeProjectData.links) || [])
        .filter(link => Number(link.task_id) === Number(task.id));
    heading.innerHTML = 'ลิงก์ <small>' + mine.length + '</small>';
    const viewer = isViewer();
    list.innerHTML = mine.length
        ? mine.map(link => '<div class="link-row">'
            + '<a href="' + escHtml(link.url) + '" target="_blank" rel="noopener noreferrer">'
            + escHtml(link.label || link.url) + '</a>'
            + (viewer ? '' : '<button type="button" class="icon-btn sm" data-act="removeTaskLink" data-args="[' + Number(link.id) + ']" aria-label="เอาลิงก์ออก: ' + escHtml(link.label || link.url) + '">×</button>')
            + '</div>')
        : '<p class="proj-note">ยังไม่มีลิงก์ วาง URL ของ PR commit หรือเอกสารด้านล่าง</p>';

    const form = document.getElementById('taskLinksForm');
    if (form) form.hidden = viewer;
    const error = document.getElementById('taskLinkError');
    if (error) error.hidden = true;
}

/**
 * เพิ่มลิงก์ให้งานที่เปิดอยู่ทันที: ตรวจรูปแบบ URL ฝั่งหน้าก่อน (ของจริงอยู่ที่เซิร์ฟเวอร์)
 * แล้ว POST และวาดรายการใหม่จากลิงก์ที่เซิร์ฟเวอร์คืนมา
 */
async function addTaskLink() {
    if (!canEditTaskExtras()) return;
    const task = panelTask();
    const urlInput = document.getElementById('taskLinkUrl');
    const labelInput = document.getElementById('taskLinkLabel');
    const error = document.getElementById('taskLinkError');
    if (!task || !urlInput || !error) return;

    const url = urlInput.value.trim();
    const label = labelInput.value.trim();
    error.hidden = true;
    if (!url) { urlInput.focus(); return; }
    const parsed = new URL(url, location.href);
    if (!['http:', 'https:'].includes(parsed.protocol) || !parsed.hostname) {
        error.textContent = 'ลิงก์ต้องขึ้นต้นด้วย http:// หรือ https://';
        error.hidden = false;
        return;
    }

    try {
        const data = await apiFetch(BASE_URL + '/api/projects/tasks/' + task.id + '/links', {
            method: 'POST',
            body: JSON.stringify({ url, label })
        });
        activeProjectData.links = data.links || [];
        urlInput.value = '';
        labelInput.value = '';
        renderTaskLinkList(task);
        toast('เพิ่มลิงก์แล้ว', 'success');
    } catch (err) {
        error.textContent = err.message || 'เพิ่มลิงก์ไม่สำเร็จ ลองอีกครั้ง';
        error.hidden = false;
    }
}

/** เอาลิงก์ของงานออกทันที แล้ววาดรายการใหม่จากที่เซิร์ฟเวอร์คืนมา */
async function removeTaskLink(linkId) {
    if (!canEditTaskExtras()) return;
    const task = panelTask();
    const error = document.getElementById('taskLinkError');
    if (!task || !error) return;
    try {
        const data = await apiFetch(BASE_URL + '/api/projects/tasks/' + task.id + '/links/' + Number(linkId), {
            method: 'DELETE'
        });
        activeProjectData.links = data.links || [];
        renderTaskLinkList(task);
        toast('เอาลิงก์ออกแล้ว', 'success');
    } catch (err) {
        error.textContent = err.message || 'เอาลิงก์ออกไม่สำเร็จ ลองอีกครั้ง';
        error.hidden = false;
    }
}

/**
 * ข้อมูลที่จะส่งพร้อมปุ่ม "บันทึกงาน" จากส่วนของไฟล์นี้
 * ส่งเฉพาะโปรเจคซอฟต์แวร์ และคนที่เซิร์ฟเวอร์อนุญาต (แขกส่งช่องพวกนี้ได้ 403)
 * ข้อมูลบั๊กส่งเมื่องานเป็นชนิดบั๊กเท่านั้น งานที่เปลี่ยนชนิดไปเก็บค่าเดิมไว้ ไม่ลบ
 *
 * @returns {object} ชุดย่อยของ payload ที่จะส่งเข้า PUT ของงาน
 */
function collectTaskExtrasPayload() {
    if (!isSoftwareProject() || !canEditTaskExtras()) return {};
    const payload = {};
    const kind = document.getElementById('editTaskKind') ? document.getElementById('editTaskKind').value : 'task';
    // ส่วนของระบบส่งเฉพาะเมื่อผู้ใช้เพิ่ม/เอาออกในแผงนี้เอง คนอื่นลบส่วนไปขณะแผงเปิด
    // จึงไม่ทำให้การบันทึกงานล้มทั้งอัน (เซิร์ฟเวอร์คงชุดเดิมไว้เมื่อไม่ส่งมา)
    if (taskComponentsTouched) {
        payload.component_ids = taskComponentIds.filter(id => componentName(id) !== null);
    }
    if (kind === 'bug') {
        payload.severity = document.getElementById('editTaskSeverity').value;
        BUG_INPUT_FIELDS.forEach(field => {
            payload[field.key] = document.getElementById(field.id).value;
        });
    }
    return payload;
}

/** เปลี่ยนชนิดงานในแผงแล้วซ่อน/แสดงส่วนข้อมูลบั๊กทันที (ส่วนส่วนของระบบและลิงก์อยู่ได้ทุกชนิด) */
function handleTaskExtrasKindChange(value) {
    const bugSection = document.getElementById('taskBugSection');
    if (!bugSection) return;
    bugSection.hidden = value !== 'bug' || isShareGuest();
}

/* ── ส่วนของระบบในหน้าตั้งค่า (ผู้ดูแลขึ้นไปจัดการได้) ── */

/** วาดชิปส่วนของระบบทั้งหมดของโปรเจคในแผงตั้งค่า พร้อมปุ่มเปลี่ยนชื่อและลบของผู้ดูแล */
function renderComponentsSettings() {
    const box = document.getElementById('componentsSettingsList');
    const form = document.getElementById('componentAddForm');
    if (!box) return;
    const admin = isProjectAdmin();
    const components = projectComponents();
    box.innerHTML = components.length
        ? components.map(component => '<span class="comp-chip">' + escHtml(component.name)
            + (admin
                ? '<button type="button" class="icon-btn sm" data-act="renameComponent" data-args="[' + Number(component.id) + ']" aria-label="เปลี่ยนชื่อส่วน: ' + escHtml(component.name) + '"><svg class="icon" aria-hidden="true"><use href="#i-edit"/></svg></button>'
                + '<button type="button" class="icon-btn sm danger" data-act="removeComponent" data-args="[' + Number(component.id) + ']" aria-label="ลบส่วน: ' + escHtml(component.name) + '">×</button>'
                : '')
            + '</span>').join('')
        : '<p class="proj-note">ยังไม่มีส่วนของระบบ เพิ่มชื่อแรกด้านล่าง เช่น "เว็บ" "แอป" "ระบบชำระเงิน"</p>';
    if (form) form.hidden = !admin;
}

/** เพิ่มส่วนของระบบจากฟอร์มในแผงตั้งค่า แล้วโหลดโปรเจคใหม่ให้ตัวกรองและชิปทุกที่ตาม */
async function submitAddComponent(e) {
    e.preventDefault();
    if (!isProjectAdmin() || !activeProjectId) return;
    const input = document.getElementById('componentNameInput');
    const name = input.value.trim();
    formErrorLine('componentError', '');
    if (!name) { input.focus(); return; }
    try {
        await apiFetch(BASE_URL + '/api/projects/' + activeProjectId + '/components', {
            method: 'POST',
            body: JSON.stringify({ name })
        });
        toast('เพิ่มส่วนของระบบแล้ว');
        await selectProject(activeProjectId);
    } catch (err) {
        formErrorLine('componentError', err.message || 'เพิ่มส่วนของระบบไม่สำเร็จ ลองอีกครั้ง');
    }
}

/** เปลี่ยนชื่อส่วนของระบบด้วยกล่องถามของ DayFlow งานที่ติดอยู่ยังติดกับส่วนเดิม */
async function renameComponent(id) {
    if (!isProjectAdmin()) return;
    const current = componentName(id);
    if (current === null) return;
    const name = (await askText({
        title: 'เปลี่ยนชื่อส่วนของระบบ',
        label: 'ชื่อใหม่',
        value: current,
        okLabel: 'บันทึก',
        required: true
    }) || '').trim();
    if (!name || name === current) return;
    try {
        await apiFetch(BASE_URL + '/api/projects/components/' + Number(id), {
            method: 'PUT',
            body: JSON.stringify({ name })
        });
        toast('เปลี่ยนชื่อส่วนของระบบแล้ว');
        await selectProject(activeProjectId);
    } catch (err) {
        toast(err.message || 'เปลี่ยนชื่อไม่สำเร็จ', 'danger');
    }
}

/** ลบส่วนของระบบหลังยืนยัน งานที่ติดอยู่จะหลุดจากส่วนนี้ตาม FK ของฐานข้อมูล */
async function removeComponent(id) {
    if (!isProjectAdmin()) return;
    const name = componentName(id);
    if (name === null) return;
    if (!await confirmAction('ลบส่วน "' + name + '" แล้วงานที่ติดอยู่จะหลุดจากส่วนนี้ บอร์ดและตัวกรองใช้ชื่อนี้ไม่ได้อีก', 'ลบส่วน', 'ลบส่วนของระบบนี้?')) return;
    try {
        await apiFetch(BASE_URL + '/api/projects/components/' + Number(id), { method: 'DELETE' });
        toast('ลบส่วนของระบบแล้ว');
        await selectProject(activeProjectId);
    } catch (err) {
        toast(err.message || 'ลบส่วนของระบบไม่สำเร็จ', 'danger');
    }
}
