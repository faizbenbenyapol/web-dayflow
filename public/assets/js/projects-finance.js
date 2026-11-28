/* =====================================================
   projects-finance.js — เครื่องมือบัญชีของโปรเจกต์บัญชีและการเงิน (P3)

   ภาพรวมงบ (REQ-F1) ค่าใช้จ่ายพร้อมขั้นอนุมัติ (REQ-F2) ใบเสร็จ (REQ-F3)
   สมุดรายชื่อ (REQ-F4) ใบเสนอราคา/ใบแจ้งหนี้ (REQ-F6–F10) และการรับเงิน
   ที่ลงรายรับส่วนตัวได้ (REQ-F11) โหลดข้อมูลจาก /api/projects/{id}/finance
   แขกลิงก์แชร์เห็นได้เฉพาะเมื่อเจ้าของเปิด "แชร์ตัวเลขเงินด้วย" (REQ-P11)
===================================================== */

let financeData = null;      // ข้อมูลบัญชีของโปรเจกต์ที่เปิดอยู่
let docItems = [];           // รายการสินค้า/บริการในกล่องเอกสาร

/** true เมื่อโปรเจกต์ที่เปิดอยู่เป็นประเภทบัญชีและการเงิน */
function isFinanceProject() {
    return !!(activeProjectData && activeProjectData.project && activeProjectData.project.type === 'finance');
}

/** true เมื่อแขกลิงก์แชร์เห็นข้อมูลเงินได้ (เจ้าของเปิดแชร์ตัวเลขเงินด้วย — REQ-P11) */
function guestSeesMoney() {
    return !!(financeData && financeData.share_show_money);
}

/** true เมื่อคนนี้จัดการข้อมูลบัญชีได้ (ไม่ใช่แขกและไม่ใช่ผู้ดูอย่างเดียว) */
function canEditFinance() {
    return !isShareGuest() && !isViewer();
}

/** true เมื่อคนนี้อนุมัติ/ออกเอกสาร/รับเงินได้ (ผู้ดูแลขึ้นไป) */
function canApproveFinance() {
    return isProjectAdmin();
}

/** เงินแบบ "1,500.00" จากค่าที่เก็บ "1500.00" */
function money(n) {
    return Number(n || 0).toLocaleString('th-TH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
}

/** โหลดข้อมูลบัญชีของโปรเจกต์ที่เปิดอยู่ (โปรเจกต์บัญชีเท่านั้น) */
async function loadFinanceData() {
    if (!isFinanceProject()) { financeData = null; return; }
    try {
        financeData = await apiFetch(BASE_URL + '/api/projects/' + activeProjectId + '/finance');
    } catch (err) {
        financeData = null;
        if (!isShareGuest()) toast(err.message || 'โหลดข้อมูลบัญชีไม่ได้', 'danger');
    }
}

/** แสดง/ซ่อนแท็บบัญชี เรียกจาก renderTaskViews ทุกครั้งที่วาดหน้าใหม่ */
function renderFinanceChrome() {
    const finance = isFinanceProject();
    // REQ-P11: แขกไม่เห็นข้อมูลเงินจนกว่าเจ้าของจะเปิด "แชร์ตัวเลขเงินด้วย"
    const visible = finance && (!isShareGuest() || guestSeesMoney());
    ['Budget', 'Expenses', 'Docs', 'Contacts'].forEach(key => show('tab' + key, visible));
    if (finance && !visible && ['budget', 'expenses', 'documents', 'contacts'].includes(projectSettingsTab)) {
        showProjectTab('board');
    }
}

/** วาดทุกแผงบัญชี (เรียกจาก renderTaskViews เมื่อโปรเจกต์บัญชีเปิดอยู่) */
function renderFinances() {
    if (!isFinanceProject() || !financeData) return;
    renderBudgets();
    renderExpenses();
    renderDocs();
    renderContacts();
}

/* ── ภาพรวมงบ (REQ-F1) ── */

/** วาดหมวดงบ: งบ / ใช้จริง (นับเฉพาะอนุมัติแล้ว) / คงเหลือ เกินงบขึ้นสีเตือน */
function renderBudgets() {
    const list = document.getElementById('budgetList');
    const empty = document.getElementById('budgetEmpty');
    const addBtn = document.getElementById('btnAddBudget');
    const admin = isProjectAdmin();
    if (addBtn) addBtn.hidden = !admin;
    const budgets = financeData.budgets || [];
    if (empty) empty.hidden = budgets.length > 0 || !admin;
    if (!list) return;

    list.innerHTML = budgets.map(cat => {
        const budget = cat.budget === null ? null : Number(cat.budget);
        const spent = Number(cat.spent || 0);
        const over = budget !== null && spent > budget;
        const ratio = budget !== null && budget > 0 ? Math.min(spent / budget * 100, 100) : 0;
        const left = budget === null ? null : Math.round((budget - spent) * 100) / 100;
        return '<div class="budget-card" data-id="' + Number(cat.id) + '">'
            + '<div class="camp-top"><h4>' + escHtml(cat.name) + '</h4>'
            + (admin
                ? '<span class="camp-actions">'
                    + '<button type="button" class="icon-btn sm" data-act="openBudgetModal" data-args="[' + Number(cat.id) + ']" aria-label="แก้ไขหมวดงบ: ' + escHtml(cat.name) + '"><svg class="icon" aria-hidden="true"><use href="#i-edit"/></svg></button>'
                    + '<button type="button" class="icon-btn sm danger" data-act="deleteBudget" data-args="[' + Number(cat.id) + ']" aria-label="ลบหมวดงบ: ' + escHtml(cat.name) + '"><svg class="icon" aria-hidden="true"><use href="#i-trash"/></svg></button>'
                    + '</span>'
                : '')
            + '</div>'
            + '<div class="camp-nums">'
            + '<div><b>' + (budget === null ? '—' : money(budget)) + '</b><span>งบ (บาท)</span></div>'
            + '<div' + (over ? ' class="over"' : '') + '><b>' + money(spent) + '</b><span>ใช้จริง (บาท)</span></div>'
            + '<div><b>' + (left === null ? '—' : money(left)) + '</b><span>คงเหลือ (บาท)</span></div>'
            + '<div><b>' + money(Math.round(ratio)) + '%</b><span>ใช้ไป</span></div>'
            + '</div>'
            + (budget !== null ? '<div class="camp-bar' + (over ? ' over' : '') + '"><i style="width:' + ratio + '%"></i></div>' : '')
            + (over ? '<p class="camp-cost">ใช้เกินงบ</p>' : '')
            + '</div>';
    }).join('');
}

/** เปิดกล่องหมวดงบ (สร้างเมื่อ id = 0 หรือแก้) */
function openBudgetModal(id) {
    if (!isProjectAdmin()) return;
    const cat = Number(id) > 0 ? (financeData.budgets || []).find(item => Number(item.id) === Number(id)) : null;
    document.getElementById('budgetId').value = cat ? Number(cat.id) : 0;
    document.getElementById('budgetName').value = cat ? cat.name : '';
    document.getElementById('budgetAmount').value = cat && cat.budget !== null ? cat.budget : '';
    document.getElementById('budgetTitle').textContent = cat ? 'แก้ไขหมวดงบ' : 'เพิ่มหมวดงบ';
    formErrorLine('budgetError', '');
    openModal('budgetModal');
    document.getElementById('budgetName').focus();
}

/** ส่งหมวดงบใหม่หรือการแก้ */
async function submitBudget(e) {
    e.preventDefault();
    if (!isProjectAdmin() || !activeProjectId) return;
    const id = parseInt(document.getElementById('budgetId').value, 10);
    const name = document.getElementById('budgetName').value.trim();
    if (!name) { formErrorLine('budgetError', 'ตั้งชื่อหมวดก่อน'); return; }
    const body = { name, budget: document.getElementById('budgetAmount').value.trim() };
    try {
        if (id > 0) await apiFetch(BASE_URL + '/api/projects/budgets/' + id, { method: 'PUT', body: JSON.stringify(body) });
        else await apiFetch(BASE_URL + '/api/projects/' + activeProjectId + '/budgets', { method: 'POST', body: JSON.stringify(body) });
        closeModal('budgetModal');
        toast(id > 0 ? 'บันทึกหมวดงบแล้ว' : 'เพิ่มหมวดงบแล้ว');
        await loadFinanceData();
        renderBudgets();
    } catch (err) {
        formErrorLine('budgetError', err.message || 'บันทึกไม่สำเร็จ ลองอีกครั้ง');
    }
}

/** ลบหมวดงบหลังยืนยัน ค่าใช้จ่ายเดิมยังอยู่แต่ไม่มีหมวด */
async function deleteBudget(id) {
    if (!isProjectAdmin()) return;
    const cat = (financeData.budgets || []).find(item => Number(item.id) === Number(id));
    if (!cat) return;
    if (!await confirmAction('ลบหมวด "' + cat.name + '" แล้วค่าใช้จ่ายที่ผูกไว้ยังอยู่แต่จะไม่มีหมวด', 'ลบหมวดงบ', 'ลบหมวดงบนี้?')) return;
    try {
        await apiFetch(BASE_URL + '/api/projects/budgets/' + Number(id), { method: 'DELETE' });
        toast('ลบหมวดงบแล้ว');
        await loadFinanceData();
        renderBudgets();
    } catch (err) {
        toast(err.message || 'ลบหมวดงบไม่สำเร็จ', 'danger');
    }
}

/* ── ค่าใช้จ่าย (REQ-F2) ── */

/** วาดรายการค่าใช้จ่าย: จำนวนเงิน หมวด ขั้น (ป้าย) ใบเสร็จ และปุ่มตามสิทธิ์ */
function renderExpenses() {
    const list = document.getElementById('expenseList');
    const empty = document.getElementById('expensesEmpty');
    const addBtn = document.getElementById('btnAddExpense');
    const editable = canEditFinance();
    if (addBtn) addBtn.hidden = !editable;
    const expenses = financeData.expenses || [];
    if (empty) empty.hidden = expenses.length > 0 || !editable;
    if (!list) return;

    const admin = canApproveFinance();
    const labels = { draft: 'ร่าง', pending: 'รออนุมัติ', approved: 'อนุมัติแล้ว', rejected: 'ไม่อนุมัติ', paid: 'จ่ายแล้ว' };
    list.innerHTML = expenses.map(ex => {
        const state = ex.state;
        let actions = '';
        if (editable) {
            if (state === 'draft' || state === 'rejected') {
                actions += '<button type="button" class="btn btn-sm" data-act="openExpenseModal" data-args="[' + Number(ex.id) + ']">แก้</button>'
                    + '<button type="button" class="btn btn-sm btn-primary" data-act="expenseSubmit" data-args="[' + Number(ex.id) + ']">ส่งขออนุมัติ</button>';
            }
            if (admin && state === 'pending') {
                const own = ex.created_by !== null && Number(ex.created_by) === Number(CURRENT_USER_ID);
                const ownNote = own && !activeProjectData.project.is_owner ? ' (ของตัวเอง — เจ้าของเป็นผู้อนุมัติ)' : '';
                actions += '<button type="button" class="btn btn-sm btn-primary" data-act="expenseApprove" data-args="[' + Number(ex.id) + ']" title="' + escHtml(ownNote) + '">อนุมัติ</button>'
                    + '<button type="button" class="btn btn-sm" data-act="expenseReject" data-args="[' + Number(ex.id) + ']">ไม่อนุมัติ</button>';
            }
            if (admin && state === 'approved') {
                actions += '<button type="button" class="btn btn-sm btn-primary" data-act="expensePay" data-args="[' + Number(ex.id) + ']">จ่ายแล้ว</button>';
            }
            if ((state === 'draft' || state === 'rejected') && (admin || Number(ex.created_by) === Number(CURRENT_USER_ID))) {
                actions += '<button type="button" class="icon-btn sm danger" data-act="deleteExpense" data-args="[' + Number(ex.id) + ']" aria-label="ลบค่าใช้จ่าย: ' + escHtml(ex.title) + '"><svg class="icon" aria-hidden="true"><use href="#i-trash"/></svg></button>';
            }
        }
        return '<div class="fin-row" data-state="' + escHtml(state) + '">'
            + '<div class="fin-row-main"><b>' + escHtml(ex.title) + '</b>'
            + '<span class="fin-amount">' + money(ex.amount) + '</span>'
            + '<span class="ch"><i></i>' + escHtml(ex.category_name || 'ไม่มีหมวด') + '</span>'
            + (ex.vendor_name ? '<span class="ch"><i></i>' + escHtml(ex.vendor_name) + '</span>' : '')
            + (ex.receipt_count > 0 ? '<span class="ch"><i></i>ใบเสร็จ ' + Number(ex.receipt_count) + '</span>' : '')
            + '</div>'
            + '<span class="appr appr-fin-' + escHtml(state) + '">' + escHtml(labels[state] || state) + '</span>'
            + '<span class="fin-actions">' + actions + '</span>'
            + '</div>';
    }).join('');
}

/** เปิดกล่องค่าใช้จ่าย (สร้างเมื่อ id = 0 หรือแก้ร่าง) เติมหมวด/ผู้ขายจากสมุด */
function openExpenseModal(id) {
    if (!canEditFinance()) return;
    const ex = Number(id) > 0 ? (financeData.expenses || []).find(item => Number(item.id) === Number(id)) : null;
    document.getElementById('expenseId').value = ex ? Number(ex.id) : 0;
    document.getElementById('expenseTitleInput').value = ex ? ex.title : '';
    document.getElementById('expenseAmount').value = ex ? ex.amount : '';
    document.getElementById('expenseDate').value = ex && ex.expense_date ? ex.expense_date : '';
    const catSelect = document.getElementById('expenseCategory');
    catSelect.innerHTML = '<option value="">ไม่มีหมวด</option>' + (financeData.budgets || []).map(cat =>
        '<option value="' + Number(cat.id) + '">' + escHtml(cat.name) + '</option>').join('');
    catSelect.value = ex && ex.category_id ? String(ex.category_id) : '';
    const vendorSelect = document.getElementById('expenseVendor');
    vendorSelect.innerHTML = '<option value="">ไม่ระบุ</option>' + (financeData.contacts || []).map(contact =>
        '<option value="' + Number(contact.id) + '">' + escHtml(contact.name) + '</option>').join('');
    vendorSelect.value = ex && ex.vendor_id ? String(ex.vendor_id) : '';
    document.getElementById('expenseNote').value = ex && ex.note ? ex.note : '';
    document.getElementById('expenseTitle').textContent = ex ? 'แก้ไขค่าใช้จ่าย' : 'เพิ่มค่าใช้จ่าย';
    formErrorLine('expenseError', '');
    openModal('expenseModal');
}

/** ส่งค่าใช้จ่ายใหม่หรือแก้ร่าง */
async function submitExpense(e) {
    e.preventDefault();
    if (!canEditFinance() || !activeProjectId) return;
    const id = parseInt(document.getElementById('expenseId').value, 10);
    const title = document.getElementById('expenseTitleInput').value.trim();
    if (!title) { formErrorLine('expenseError', 'ตั้งชื่อรายการก่อน'); return; }
    const body = {
        title,
        amount: document.getElementById('expenseAmount').value.trim(),
        category_id: document.getElementById('expenseCategory').value || null,
        vendor_id: document.getElementById('expenseVendor').value || null,
        expense_date: document.getElementById('expenseDate').value,
        note: document.getElementById('expenseNote').value.trim(),
    };
    try {
        if (id > 0) await apiFetch(BASE_URL + '/api/projects/expenses/' + id, { method: 'PUT', body: JSON.stringify(body) });
        else await apiFetch(BASE_URL + '/api/projects/' + activeProjectId + '/expenses', { method: 'POST', body: JSON.stringify(body) });
        closeModal('expenseModal');
        toast(id > 0 ? 'บันทึกค่าใช้จ่ายแล้ว' : 'เพิ่มค่าใช้จ่ายแล้ว');
        await loadFinanceData();
        renderExpenses();
        renderBudgets();
    } catch (err) {
        formErrorLine('expenseError', err.message || 'บันทึกไม่สำเร็จ ลองอีกครั้ง');
    }
}

/** เปลี่ยนขั้นค่าใช้จ่าย action: submit/approve/reject/pay (pay มีช่องลงส่วนตัว) */
async function changeExpenseState(id, action) {
    if (!canEditFinance()) return;
    let personalEntry = false;
    if (action === 'pay') {
        // REQ-F11: ช่องติ๊ก "ลงรายรับรายจ่ายของฉันด้วย" ถามด้วยกล่องของ DayFlow
        personalEntry = await confirmAction(
            'จะเกิดรายการรายจ่ายในเมนูรายรับรายจ่ายของคุณด้วย (เฉพาะของคุณ) — กดปุ่มนี้เพื่อบันทึกจ่ายแล้วพร้อมลงส่วนตัว หรือกดยกเลิกเพื่อบันทึกจ่ายแล้วอย่างเดียว',
            'บันทึกจ่ายแล้ว + ลงส่วนตัว', 'ลงรายรับรายจ่ายของฉันด้วย?', 'primary');
    }
    try {
        await apiFetch(BASE_URL + '/api/projects/expenses/' + Number(id) + '/state', {
            method: 'POST',
            body: JSON.stringify({ action, personal_entry: personalEntry })
        });
        toast('บันทึกแล้ว', 'success');
        await loadFinanceData();
        renderExpenses();
        renderBudgets();
    } catch (err) {
        toast(err.message || 'ทำรายการไม่สำเร็จ', 'danger');
    }
}

/** ปุ่มจากรายการ: ส่งขออนุมัติ (สมาชิกขึ้นไป) */
function expenseSubmit(id) {
    changeExpenseState(id, 'submit');
}

/** ปุ่มจากรายการ: อนุมัติ (เจ้าของ/ผู้ดูแล) */
function expenseApprove(id) {
    changeExpenseState(id, 'approve');
}

/** ปุ่มจากรายการ: ไม่อนุมัติ (เจ้าของ/ผู้ดูแล) */
function expenseReject(id) {
    changeExpenseState(id, 'reject');
}

/** ปุ่มจากรายการ: จ่ายแล้ว พร้อมถามลงรายรับรายจ่ายส่วนตัว (REQ-F11) */
function expensePay(id) {
    changeExpenseState(id, 'pay');
}

/** ลบค่าใช้จ่าย (ร่าง/rejected) หลังยืนยัน */
async function deleteExpense(id) {
    if (!await confirmAction('ลบค่าใช้จ่ายนี้ออกจากรายการ?', 'ลบ', 'ลบค่าใช้จ่าย?')) return;
    try {
        await apiFetch(BASE_URL + '/api/projects/expenses/' + Number(id), { method: 'DELETE' });
        toast('ลบค่าใช้จ่ายแล้ว');
        await loadFinanceData();
        renderExpenses();
        renderBudgets();
    } catch (err) {
        toast(err.message || 'ลบไม่สำเร็จ', 'danger');
    }
}

/* ── เอกสารขาย (REQ-F6–F10) ── */

/** ป้ายสถานะเอกสารที่ผู้ใช้เห็น (คำนวณฝั่งเซิร์ฟเวอร์ — REQ-F9) */
const DOC_STATUS_LABEL = {
    draft: 'ร่าง', issued: 'ออกแล้ว', sent: 'ส่งแล้ว', partial: 'ชำระบางส่วน',
    paid: 'ชำระแล้ว', overdue: 'เกินกำหนด', cancelled: 'ยกเลิก',
};

/** วาดรายการเอกสารทั้งสองชนิด พร้อมปุ่มตามสถานะและสิทธิ์ */
function renderDocs() {
    const list = document.getElementById('docList');
    const empty = document.getElementById('docsEmpty');
    const editable = canEditFinance();
    const admin = canApproveFinance();
    const btnQ = document.getElementById('btnNewQuotation');
    const btnI = document.getElementById('btnNewInvoice');
    if (btnQ) btnQ.hidden = !editable;
    if (btnI) btnI.hidden = !editable;
    const docs = financeData.documents || [];
    if (empty) empty.hidden = docs.length > 0 || !editable;
    if (!list) return;

    list.innerHTML = docs.map(doc => {
        const state = doc.computed_status;
        const label = DOC_STATUS_LABEL[state] || state;
        const issued = doc.state !== 'draft' && doc.state !== 'cancelled';
        let actions = '';
        if (doc.state === 'draft' && editable) {
            actions += '<button type="button" class="btn btn-sm" data-act="openDocModal" data-args=\'["' + doc.doc_type + '", ' + Number(doc.id) + ']\'>แก้</button>';
        }
        if (doc.state === 'draft' && admin) {
            actions += '<button type="button" class="btn btn-sm btn-primary" data-act="issueDoc" data-args="[' + Number(doc.id) + ']">ออกเอกสาร</button>';
        }
        if (doc.state === 'issued' && admin) {
            actions += '<button type="button" class="btn btn-sm" data-act="markDocSent" data-args="[' + Number(doc.id) + ']">ส่งแล้ว</button>';
        }
        if (doc.doc_type === 'quotation' && issued && editable) {
            actions += '<button type="button" class="btn btn-sm" data-act="convertDoc" data-args="[' + Number(doc.id) + ']">แปลงเป็นใบแจ้งหนี้</button>';
        }
        if ((doc.state === 'issued' || doc.state === 'sent') && admin) {
            actions += '<button type="button" class="btn btn-sm btn-primary" data-act="openPaymentModal" data-args="[' + Number(doc.id) + ']">รับเงิน</button>';
        }
        if (doc.state === 'draft' && editable) {
            actions += '<button type="button" class="icon-btn sm danger" data-act="deleteDoc" data-args="[' + Number(doc.id) + ']" aria-label="ลบร่าง"><svg class="icon" aria-hidden="true"><use href="#i-trash"/></svg></button>';
        }
        if ((doc.state === 'issued' || doc.state === 'sent') && admin) {
            actions += '<button type="button" class="btn btn-sm" data-act="cancelDoc" data-args="[' + Number(doc.id) + ']">ยกเลิก</button>';
        }
        const items = (doc.items || []).map(item =>
            '<li><span>' + escHtml(item.description) + ' × ' + escHtml(item.quantity) + '</span>'
            + '<b>' + money(item.line_total) + '</b></li>').join('');
        const payments = (doc.payments || []).map(payment =>
            '<li><span>รับแล้ว ' + escHtml(payment.received_by_name || '') + '</span><b>' + money(payment.amount) + '</b>'
            + (admin ? '<button type="button" class="icon-btn sm danger" data-act="deletePayment" data-args=\'[' + Number(doc.id) + ', ' + Number(payment.id) + ']\' aria-label="ยกเลิกการรับเงิน">×</button>' : '')
            + '</li>').join('');
        return '<div class="doc-card" data-status="' + escHtml(state) + '">'
            + '<div class="camp-top"><h4>' + escHtml(DOC_STATUS_LABEL.docTypeLabel && '' ? '' : '') + escHtml(doc.doc_type === 'invoice' ? 'ใบแจ้งหนี้' : 'ใบเสนอราคา')
            + (doc.doc_number ? ' <span class="key">' + escHtml(doc.doc_number) + '</span>' : ' <span class="proj-note">(ร่าง)</span>')
            + '</h4>'
            + '<span class="appr appr-doc-' + escHtml(state) + '">' + escHtml(label) + '</span>'
            + '</div>'
            + '<p class="camp-dates">'
            + (doc.contact_name ? 'ลูกค้า: ' + escHtml(doc.contact_name) + ' · ' : '')
            + (doc.issue_date ? 'วันที่ ' + escHtml(formatDate(doc.issue_date)) : '')
            + (doc.due_date ? ' · ครบกำหนด ' + escHtml(formatDate(doc.due_date)) : '')
            + '</p>'
            + '<ul class="doc-items-list">' + items + '</ul>'
            + '<div class="doc-totals">'
            + '<span>ยอดก่อน VAT <b>' + money(doc.subtotal) + '</b></span>'
            + '<span>VAT <b>' + money(doc.vat) + '</b></span>'
            + '<span>หัก ณ ที่จ่าย ' + escHtml(doc.withholding_rate) + '% <b>' + money(doc.withholding) + '</b></span>'
            + '<span class="doc-net">รับสุทธิ <b>' + money(doc.net_total) + '</b></span>'
            + '</div>'
            + (payments ? '<ul class="doc-items-list doc-payments">' + payments + '</ul>' : '')
            + (doc.quotation_id ? '<p class="proj-note">แปลงจากใบเสนอราคา</p>' : '')
            + '<div class="fin-actions">' + actions
            + (issued ? '<a class="btn btn-sm" href="' + BASE_URL + '/projects/print/' + Number(doc.id) + '" target="_blank" rel="noopener">พิมพ์ / PDF</a>' : '')
            + '</div>'
            + '</div>';
    }).join('');
}

/** เปิดกล่องเอกสาร (สร้างตามชนิด หรือแก้ร่าง) พร้อมตัวแก้รายการสินค้า */
function openDocModal(type, id) {
    if (!canEditFinance()) return;
    const doc = Number(id) > 0 ? (financeData.documents || []).find(item => Number(item.id) === Number(id)) : null;
    document.getElementById('docId').value = doc ? Number(doc.id) : 0;
    document.getElementById('docType').value = doc ? doc.doc_type : type;
    document.getElementById('docTitle').textContent = doc
        ? 'แก้ไข' + (doc.doc_type === 'invoice' ? 'ใบแจ้งหนี้' : 'ใบเสนอราคา') + (doc.doc_number ? ' ' + doc.doc_number : '')
        : (type === 'invoice' ? 'ใบแจ้งหนี้ใหม่' : 'ใบเสนอราคาใหม่');
    const contactSelect = document.getElementById('docContact');
    contactSelect.innerHTML = '<option value="">ไม่ระบุ</option>' + (financeData.contacts || []).map(contact =>
        '<option value="' + Number(contact.id) + '">' + escHtml(contact.name) + '</option>').join('');
    contactSelect.value = doc && doc.contact_id ? String(doc.contact_id) : '';
    document.getElementById('docIssueDate').value = doc && doc.issue_date ? doc.issue_date : serverToday();
    document.getElementById('docVatMode').value = doc ? doc.vat_mode : 'excluded';
    document.getElementById('docWht').value = doc ? doc.withholding_rate : '0';
    document.getElementById('docNote').value = doc && doc.note ? doc.note : '';
    docItems = doc ? (doc.items || []).map(item => ({
        description: item.description,
        quantity: item.quantity,
        unit_price: item.unit_price,
        line_discount: item.line_discount,
    })) : [{ description: '', quantity: '1', unit_price: '', line_discount: '0' }];
    renderDocItems();
    formErrorLine('docError', '');
    openModal('docModal');
}

/** วาดแถวรายการสินค้า/บริการในกล่องเอกสาร พร้อมยอดบรรทัดที่คำนวณสด ๆ */
function renderDocItems() {
    const box = document.getElementById('docItems');
    if (!box) return;
    box.innerHTML = docItems.map((item, index) => {
        const total = ProjectDocumentLine(item);
        const field = (key, placeholder, value, extra) => '<input type="text" class="form-control"'
            + ' placeholder="' + placeholder + '" value="' + escHtml(value) + '"'
            + (extra || '') + ' data-act="docItemField"'
            + ' data-args="[' + Number(index) + ', &quot;' + key + '&quot;, &quot;$value&quot;]"'
            + ' data-on="change">';
        return '<div class="doc-item-row" data-index="' + Number(index) + '">'
            + field('description', 'รายละเอียด', item.description, ' maxlength="255"')
            + field('quantity', 'จำนวน', item.quantity, ' inputmode="decimal"')
            + field('unit_price', 'ราคา', item.unit_price, ' inputmode="decimal"')
            + field('line_discount', 'ส่วนลด', item.line_discount, ' inputmode="decimal"')
            + '<b>' + money(total) + '</b>'
            + (docItems.length > 1 ? '<button type="button" class="icon-btn sm danger" data-act="removeDocItem" data-args="[' + Number(index) + ']" aria-label="เอาบรรทัดนี้ออก">×</button>' : '')
            + '</div>';
    }).join('');
}

/** ยอดบรรทัดคำนวณฝั่งหน้าจอตามกฎเดียวกับเซิร์ฟเวอร์ (ปัดครึ่งขึ้นที่ระดับบรรทัด) */
function ProjectDocumentLine(item) {
    const qty = parseFloat(item.quantity) || 0;
    const price = parseFloat(item.unit_price) || 0;
    const discount = parseFloat(item.line_discount) || 0;
    const gross = Math.round(qty * price * 100) / 100;
    return Math.round((gross - discount) * 100) / 100;
}

/** แก้ช่องหนึ่งของบรรทัดหนึ่ง แล้ววาดยอดใหม่ */
function docItemField(index, key, value) {
    const item = docItems[Number(index)];
    if (!item) return;
    item[key] = value;
    renderDocItems();
}

/** เพิ่มบรรทัดรายการ */
function addDocItem() {
    docItems.push({ description: '', quantity: '1', unit_price: '', line_discount: '0' });
    renderDocItems();
}

/** เอาบรรทัดหนึ่งออก */
function removeDocItem(index) {
    if (docItems.length <= 1) return;
    docItems.splice(Number(index), 1);
    renderDocItems();
}

/** ส่งเอกสาร (สร้างร่างใหม่หรือแก้ร่างเดิม) */
async function submitDoc(e) {
    e.preventDefault();
    if (!canEditFinance() || !activeProjectId) return;
    const id = parseInt(document.getElementById('docId').value, 10);
    const body = {
        doc_type: document.getElementById('docType').value,
        contact_id: document.getElementById('docContact').value || null,
        issue_date: document.getElementById('docIssueDate').value,
        due_date: '',
        vat_mode: document.getElementById('docVatMode').value,
        withholding_rate: document.getElementById('docWht').value,
        note: document.getElementById('docNote').value.trim(),
        items: docItems,
    };
    try {
        let savedId = id;
        if (id > 0) await apiFetch(BASE_URL + '/api/projects/documents/' + id, { method: 'PUT', body: JSON.stringify(body) });
        else savedId = (await apiFetch(BASE_URL + '/api/projects/' + activeProjectId + '/documents', { method: 'POST', body: JSON.stringify(body) })).id;
        closeModal('docModal');
        toast('บันทึกเอกสารแล้ว');
        await loadFinanceData();
        renderDocs();
        if (body.doc_type === 'invoice') {
            // ใบแจ้งหนี้ควรมีวันครบกำหนด: เปิดแผงรายการให้ผู้ใช้เติมต่อได้
            toast('อย่าลืมตั้งวันครบกำหนดในร่าง (แก้ที่ปุ่ม "แก้")', 'info');
        }
    } catch (err) {
        formErrorLine('docError', err.message || 'บันทึกไม่สำเร็จ ลองอีกครั้ง');
    }
}

/** ออกเอกสาร (ผู้ดูแล) เลขเอกสารจะออกตอนนี้ และยอดถูกตรึง */
async function issueDoc(id) {
    if (!canApproveFinance()) return;
    if (!await confirmAction('ออกเอกสารแล้วแก้ตัวเลขไม่ได้อีก (แก้ได้เฉพาะหมายเหตุและวันครบกำหนด) ออกเลย?', 'ออกเอกสาร', 'ออกเอกสารนี้?')) return;
    try {
        const res = await apiFetch(BASE_URL + '/api/projects/documents/' + Number(id) + '/issue', {
            method: 'POST',
            body: JSON.stringify({})
        });
        toast('ออกเอกสารเลขที่ ' + res.doc_number, 'success');
        await loadFinanceData();
        renderDocs();
    } catch (err) {
        toast(err.message || 'ออกเอกสารไม่สำเร็จ', 'danger');
    }
}

/** ทำเครื่องหมายส่งแล้ว */
async function markDocSent(id) {
    if (!canApproveFinance()) return;
    try {
        await apiFetch(BASE_URL + '/api/projects/documents/' + Number(id) + '/sent', { method: 'POST', body: JSON.stringify({}) });
        toast('ทำเครื่องหมายส่งแล้ว', 'success');
        await loadFinanceData();
        renderDocs();
    } catch (err) {
        toast(err.message || 'ทำรายการไม่สำเร็จ', 'danger');
    }
}

/** ยกเลิกเอกสารที่ออกแล้ว (เลขยังอยู่ ใช้ซ้ำไม่ได้ — REQ-F7) */
async function cancelDoc(id) {
    if (!canApproveFinance()) return;
    if (!await confirmAction('ยกเลิกแล้วแก้ไม่ได้อีก เลขเอกสารยังค้างใช้ซ้ำไม่ได้ ยกเลิกเลย?', 'ยกเลิกเอกสาร', 'ยกเลิกเอกสารนี้?')) return;
    try {
        await apiFetch(BASE_URL + '/api/projects/documents/' + Number(id) + '/cancel', { method: 'POST', body: JSON.stringify({}) });
        toast('ยกเลิกเอกสารแล้ว');
        await loadFinanceData();
        renderDocs();
    } catch (err) {
        toast(err.message || 'ยกเลิกไม่สำเร็จ', 'danger');
    }
}

/** ลบร่าง (เอกสารที่ออกแล้วลบไม่ได้) */
async function deleteDoc(id) {
    if (!canEditFinance()) return;
    if (!await confirmAction('ลบร่างนี้ทิ้ง?', 'ลบร่าง', 'ลบร่างเอกสาร?')) return;
    try {
        await apiFetch(BASE_URL + '/api/projects/documents/' + Number(id), { method: 'DELETE' });
        toast('ลบร่างแล้ว');
        await loadFinanceData();
        renderDocs();
    } catch (err) {
        toast(err.message || 'ลบไม่สำเร็จ', 'danger');
    }
}

/** แปลงใบเสนอราคาเป็นใบแจ้งหนี้ร่าง (REQ-F8) */
async function convertDoc(id) {
    if (!canEditFinance()) return;
    try {
        const res = await apiFetch(BASE_URL + '/api/projects/documents/' + Number(id) + '/convert', { method: 'POST', body: JSON.stringify({}) });
        toast('สร้างใบแจ้งหนี้ร่างแล้ว', 'success');
        await loadFinanceData();
        renderDocs();
        openDocModal('invoice', res.id);
    } catch (err) {
        toast(err.message || 'แปลงเอกสารไม่สำเร็จ', 'danger');
    }
}

/** เปิดกล่องรับเงิน พร้อมยอดค้างของเอกสาร */
function openPaymentModal(id) {
    if (!canApproveFinance()) return;
    const doc = (financeData.documents || []).find(item => Number(item.id) === Number(id));
    if (!doc) return;
    document.getElementById('paymentDocId').value = Number(doc.id);
    document.getElementById('paymentTitle').textContent = 'บันทึกการรับเงิน ' + (doc.doc_number || '');
    document.getElementById('paymentOutstanding').textContent =
        'ยอดรับสุทธิ ' + money(doc.net_total) + ' · รับแล้ว ' + money(doc.paid_amount) + ' · ค้าง ' + money(doc.outstanding);
    document.getElementById('paymentAmount').value = doc.outstanding;
    document.getElementById('paymentPersonal').checked = true;
    formErrorLine('paymentError', '');
    openModal('paymentModal');
}

/** บันทึกการรับเงิน ติ๊กลงรายรับส่วนตัวได้ (REQ-F11) เกินค้างเซิร์ฟเวอร์ปฏิเสธ (EDGE-F3) */
async function submitPayment(e) {
    e.preventDefault();
    if (!canApproveFinance()) return;
    const docId = parseInt(document.getElementById('paymentDocId').value, 10);
    try {
        await apiFetch(BASE_URL + '/api/projects/documents/' + docId + '/payments', {
            method: 'POST',
            body: JSON.stringify({
                amount: document.getElementById('paymentAmount').value.trim(),
                personal_entry: document.getElementById('paymentPersonal').checked,
            })
        });
        closeModal('paymentModal');
        toast('บันทึกการรับเงินแล้ว', 'success');
        await loadFinanceData();
        renderDocs();
    } catch (err) {
        formErrorLine('paymentError', err.message || 'บันทึกไม่สำเร็จ ลองอีกครั้ง');
    }
}

/** ยกเลิกการรับเงินหนึ่งครั้ง รายการรายรับส่วนตัวถูกลบตาม (REQ-F11) */
async function deletePayment(docId, paymentId) {
    if (!canApproveFinance()) return;
    if (!await confirmAction('ยกเลิกการรับเงินนี้? รายการรายรับส่วนตัวที่เคยลงไปจะถูกลบตาม', 'ยกเลิกการรับเงิน', 'ยกเลิกการรับเงิน?')) return;
    try {
        await apiFetch(BASE_URL + '/api/projects/documents/' + Number(docId) + '/payments/' + Number(paymentId), { method: 'DELETE' });
        toast('ยกเลิกการรับเงินแล้ว');
        await loadFinanceData();
        renderDocs();
    } catch (err) {
        toast(err.message || 'ยกเลิกไม่สำเร็จ', 'danger');
    }
}

/* ── สมุดรายชื่อ (REQ-F4) ── */

/** วาดรายชื่อลูกค้า/ผู้ขาย */
function renderContacts() {
    const list = document.getElementById('contactList');
    const empty = document.getElementById('contactsEmpty');
    const addBtn = document.getElementById('btnAddContact');
    const editable = canEditFinance();
    if (addBtn) addBtn.hidden = !editable;
    const contacts = financeData.contacts || [];
    if (empty) empty.hidden = contacts.length > 0 || !editable;
    if (!list) return;

    list.innerHTML = contacts.map(contact => {
        let actions = '';
        if (editable) {
            actions += '<button type="button" class="btn btn-sm" data-act="openContactModal" data-args="[' + Number(contact.id) + ']">แก้</button>'
                + '<button type="button" class="icon-btn sm danger" data-act="deleteContact" data-args="[' + Number(contact.id) + ']" aria-label="ลบรายชื่อ: ' + escHtml(contact.name) + '"><svg class="icon" aria-hidden="true"><use href="#i-trash"/></svg></button>';
        }
        return '<div class="fin-row">'
            + '<div class="fin-row-main"><b>' + escHtml(contact.name) + '</b>'
            + (contact.tax_id ? '<span class="ch"><i></i>เลขผู้เสียภาษี ' + escHtml(contact.tax_id) + '</span>' : '')
            + (contact.branch ? '<span class="ch"><i></i>สาขา ' + escHtml(contact.branch) + '</span>' : '')
            + (contact.contact_name ? '<span class="ch"><i></i>' + escHtml(contact.contact_name) + '</span>' : '')
            + (contact.phone ? '<span class="ch"><i></i>' + escHtml(contact.phone) + '</span>' : '')
            + (contact.address ? '<span class="fin-note">' + escHtml(contact.address) + '</span>' : '')
            + '</div>'
            + '<span class="fin-actions">' + actions + '</span>'
            + '</div>';
    }).join('');
}

/** เปิดกล่องรายชื่อ (สร้างหรือแก้) */
function openContactModal(id) {
    if (!canEditFinance()) return;
    const contact = Number(id) > 0 ? (financeData.contacts || []).find(item => Number(item.id) === Number(id)) : null;
    document.getElementById('contactId').value = contact ? Number(contact.id) : 0;
    document.getElementById('contactNameInput').value = contact ? contact.name : '';
    document.getElementById('contactAddress').value = contact && contact.address ? contact.address : '';
    document.getElementById('contactTaxId').value = contact && contact.tax_id ? contact.tax_id : '';
    document.getElementById('contactBranch').value = contact && contact.branch ? contact.branch : '';
    document.getElementById('contactPerson').value = contact && contact.contact_name ? contact.contact_name : '';
    document.getElementById('contactPhone').value = contact && contact.phone ? contact.phone : '';
    document.getElementById('contactTitle').textContent = contact ? 'แก้ไขรายชื่อ' : 'เพิ่มรายชื่อ';
    formErrorLine('contactError', '');
    openModal('contactModal');
}

/** ส่งรายชื่อใหม่หรือการแก้ */
async function submitContact(e) {
    e.preventDefault();
    if (!canEditFinance() || !activeProjectId) return;
    const id = parseInt(document.getElementById('contactId').value, 10);
    const name = document.getElementById('contactNameInput').value.trim();
    if (!name) { formErrorLine('contactError', 'ตั้งชื่อก่อน'); return; }
    const body = {
        name,
        address: document.getElementById('contactAddress').value.trim(),
        tax_id: document.getElementById('contactTaxId').value.trim(),
        branch: document.getElementById('contactBranch').value.trim(),
        contact_name: document.getElementById('contactPerson').value.trim(),
        phone: document.getElementById('contactPhone').value.trim(),
    };
    try {
        if (id > 0) await apiFetch(BASE_URL + '/api/projects/contacts/' + id, { method: 'PUT', body: JSON.stringify(body) });
        else await apiFetch(BASE_URL + '/api/projects/' + activeProjectId + '/contacts', { method: 'POST', body: JSON.stringify(body) });
        closeModal('contactModal');
        toast(id > 0 ? 'บันทึกรายชื่อแล้ว' : 'เพิ่มรายชื่อแล้ว');
        await loadFinanceData();
        renderContacts();
    } catch (err) {
        formErrorLine('contactError', err.message || 'บันทึกไม่สำเร็จ ลองอีกครั้ง');
    }
}

/** ลบรายชื่อหลังยืนยัน เอกสารที่เคยเลือกยังอยู่แต่ไม่มีผู้ซื้อ/ผู้ขาย */
async function deleteContact(id) {
    if (!canEditFinance()) return;
    const contact = (financeData.contacts || []).find(item => Number(item.id) === Number(id));
    if (!contact) return;
    if (!await confirmAction('ลบรายชื่อ "' + contact.name + '"? เอกสารที่เคยเลือกรายชื่อนี้จะไม่มีผู้ซื้อ/ผู้ขาย', 'ลบรายชื่อ', 'ลบรายชื่อนี้?')) return;
    try {
        await apiFetch(BASE_URL + '/api/projects/contacts/' + Number(id), { method: 'DELETE' });
        toast('ลบรายชื่อแล้ว');
        await loadFinanceData();
        renderContacts();
    } catch (err) {
        toast(err.message || 'ลบไม่สำเร็จ', 'danger');
    }
}

/* ── ตั้งค่า: ผู้ออกเอกสาร (REQ-F5) + แชร์ตัวเลขเงิน (REQ-P11) ── */

/** เติมแผงตั้งค่า "บัญชี": ผู้ออกเอกสาร โลโก้ และสวิตช์แชร์ตัวเลขเงิน */
function renderFinanceSettings() {
    const project = activeProjectData && activeProjectData.project;
    const finance = !!project && project.type === 'finance';
    const nav = document.getElementById('settingsNavFinance');
    if (nav) nav.hidden = !finance;
    if (!finance) {
        if (projectSettingsSection === 'finance') showSettingsSection('team');
        return;
    }
    const admin = isProjectAdmin();
    const toggle = document.getElementById('shareShowMoneyToggle');
    if (toggle) toggle.checked = !!(financeData && financeData.share_show_money);
    const save = document.getElementById('issuerSave');
    const logoInput = document.getElementById('issuerLogoInput');
    const preview = document.getElementById('issuerLogoPreview');
    if (save) save.hidden = !admin;
    if (logoInput) logoInput.disabled = !admin;
    if (preview) {
        preview.hidden = !(financeData && financeData.issuer && financeData.issuer.has_logo);
        if (financeData && financeData.issuer && financeData.issuer.has_logo) {
            preview.src = BASE_URL + '/api/projects/' + activeProjectId + '/logo';
        }
    }
    const issuer = financeData ? financeData.issuer : null;
    document.getElementById('issuerName').value = issuer && issuer.name ? issuer.name : '';
    document.getElementById('issuerAddress').value = issuer && issuer.address ? issuer.address : '';
    document.getElementById('issuerTaxId').value = issuer && issuer.tax_id ? issuer.tax_id : '';
    document.getElementById('issuerBranch').value = issuer && issuer.branch ? issuer.branch : '';
    ['issuerName', 'issuerAddress', 'issuerTaxId', 'issuerBranch'].forEach(id => {
        const el = document.getElementById(id);
        if (el) el.disabled = !admin;
    });
}

/** บันทึกข้อมูลผู้ออกเอกสาร */
async function saveIssuer() {
    if (!isProjectAdmin() || !activeProjectId) return;
    try {
        await apiFetch(BASE_URL + '/api/projects/' + activeProjectId + '/issuer', {
            method: 'PUT',
            body: JSON.stringify({
                issuer_name: document.getElementById('issuerName').value.trim(),
                issuer_address: document.getElementById('issuerAddress').value.trim(),
                issuer_tax_id: document.getElementById('issuerTaxId').value.trim(),
                issuer_branch: document.getElementById('issuerBranch').value.trim(),
            })
        });
        toast('บันทึกผู้ออกเอกสารแล้ว');
        await loadFinanceData();
        renderFinanceSettings();
    } catch (err) {
        toast(err.message || 'บันทึกไม่สำเร็จ', 'danger');
    }
}

/** อัปโหลดโลโก้ผู้ออกเอกสาร (REQ-F5) */
async function uploadIssuerLogo() {
    if (!isProjectAdmin() || !activeProjectId) return;
    const input = document.getElementById('issuerLogoInput');
    if (!input.files || !input.files[0]) return;
    const body = new FormData();
    body.append('file', input.files[0]);
    const csrf = document.querySelector('meta[name="csrf-token"]').content;
    try {
        const res = await fetch(BASE_URL + '/api/projects/' + activeProjectId + '/logo', {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'X-CSRF-Token': csrf },
            body,
        });
        const data = await res.json().catch(() => ({}));
        if (!res.ok) throw new Error(data.error || 'อัปโหลดไม่สำเร็จ');
        toast('เปลี่ยนโลโก้แล้ว', 'success');
        await loadFinanceData();
        renderFinanceSettings();
    } catch (err) {
        toast(err.message || 'อัปโหลดไม่สำเร็จ', 'danger');
    }
}

/** เปิด/ปิด "แชร์ตัวเลขเงินด้วย" ของลิงก์แชร์ (REQ-P11) */
async function saveShareShowMoney(checked) {
    if (!isProjectAdmin() || !activeProjectId) return;
    try {
        await apiFetch(BASE_URL + '/api/projects/' + activeProjectId + '/issuer', {
            method: 'PUT',
            body: JSON.stringify({ share_show_money: !!checked })
        });
        toast(checked ? 'คนดูลิงก์แชร์จะเห็นตัวเลขเงินแล้ว' : 'คนดูลิงก์แชร์จะไม่เห็นตัวเลขเงินแล้ว');
        await loadFinanceData();
        renderFinanceChrome();
        renderFinances();
    } catch (err) {
        toast(err.message || 'บันทึกไม่สำเร็จ', 'danger');
    }
}

/* ── ต่อเข้ากับการวาดหน้า: projects.js เรียก loadFinanceData() ก่อน renderTaskViews ── */
