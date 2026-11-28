// =====================================================
// notes-quick.js — จดด่วนจากทุกหน้า (โน้ต v2 REQ-N1)
//
// ช่องเดียว บรรทัดแรกเป็นหัวข้อโน้ต ที่เหลือเป็นเนื้อหา Enter จด Shift+Enter
// ขึ้นบรรทัดใหม่ ส่งไม่สำเร็จเก็บข้อความไว้ในช่องให้กดส่งใหม่ (EDGE-N1)
// ช่องว่างไม่สร้างโน้ตเปล่า (EDGE-N3)
// ทางเข้า: ปุ่มบนแถบบน (dialog) · กล่องบนหน้าวันนี้ · หน้า /share-capture ที่รับ
// ข้อความแชร์เข้าแอปจากมือถือ (PWA share target)
// =====================================================
(function () {
    'use strict';

    const sheet = document.getElementById('quickNoteSheet');
    const form = document.getElementById('quickNoteForm');
    const text = document.getElementById('qnText');
    const statusEl = document.getElementById('quickNoteStatus');
    const todayForm = document.getElementById('qcTodayForm');
    const todayText = document.getElementById('qcTodayText');

    function setStatus(el, message) {
        if (!el) return;
        el.textContent = message || '';
        el.hidden = !message;
    }

    // เรียก API เดียว: เซิร์ฟเวอร์แยกหัวข้อ/เนื้อหา สร้างโน้ต ผูกแท็ก จบในคำขอเดียว
    // apiFetch คืนข้อมูล JSON ที่ parse แล้ว (ไม่ใช่ Response) และโยน Error พร้อม
    // .data.error เมื่อเซิร์ฟเวอร์ตอบไม่สำเร็จ — จัดรูปเป็นข้อความใน status ที่นี่ที่เดียว
    async function capture(value, statusTarget) {
        try {
            return await apiFetch(BASE_URL + '/api/notes/quick', {
                method: 'POST',
                body: JSON.stringify({ text: value })
            });
        } catch (err) {
            setStatus(statusTarget, (err && err.data && err.data.error) || 'เน็ตมีปัญหา ลองส่งใหม่อีกครั้ง');
            throw err;
        }
    }

    function wire(formEl, inputEl, statusTarget, afterSaved) {
        if (!formEl || !inputEl) return;
        inputEl.addEventListener('keydown', function (e) {
            if (e.key === 'Enter' && !e.shiftKey) {
                e.preventDefault();
                formEl.requestSubmit();
            }
        });
        formEl.addEventListener('submit', async function (e) {
            e.preventDefault();
            const value = inputEl.value.trim();
            if (!value) return; // ช่องว่างไม่สร้างโน้ตเปล่า (EDGE-N3)
            const btn = formEl.querySelector('button[type="submit"]');
            if (btn) btn.disabled = true;
            setStatus(statusTarget, '');
            try {
                const data = await capture(value, statusTarget);
                inputEl.value = '';
                toast('จดแล้ว: ' + (data.title || 'ไม่มีชื่อ'));
                if (afterSaved) afterSaved();
            } catch (err) { /* ข้อความ error แสดงที่ status แล้ว ช่องคงค่าเดิม */ }
            if (btn) btn.disabled = false;
            inputEl.focus();
        });
    }

    // ปุ่มบนแถบบนเปิด dialog (มีเฉพาะโหมดแอปปกติ หน้าแชร์ไม่มีแถบนี้)
    if (sheet && form && text) {
        document.addEventListener('click', function (e) {
            if (e.target.closest('[data-act="openQuickNote"]')) {
                setStatus(statusEl, '');
                sheet.showModal();
                text.focus();
            }
        });
        wire(form, text, statusEl, function () { sheet.close(); });
    }

    // กล่องบนหน้าวันนี้: จดแล้วข้อความหายจากช่อง ไม่เปลี่ยนหน้า
    wire(todayForm, todayText, null);

    // แชร์เข้าแอปจากมือถือ: /share-capture?text=… เปิดช่องพร้อมข้อความรออยู่
    // แชร์ข้อความ หัวข้อ หรือลิงก์ก็มาเป็น text รวมกันเป็นก้อนเดียว
    // แล้วล้าง query ใน URL กันรีเฟรชแล้วเปิดซ้ำ
    if (window.location.pathname.replace(/\/+$/, '') === BASE_URL + '/share-capture') {
        const parts = new URLSearchParams(window.location.search).getAll('text').filter(Boolean);
        if (sheet && parts.length > 0) {
            text.value = parts.join('\n');
            sheet.showModal();
            text.focus();
        }
        history.replaceState(null, '', window.location.pathname);
    }
})();
