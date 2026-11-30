// =====================================================
// public/assets/js/safe.js — หน้าตู้เซฟ
//
// อ่านสถานะจาก /api/safe/status แล้วเปิดหน้าจอเดียว: ตั้งค่า ใส่ PIN พัก ลืม PIN
// หรือรายการ ความลับโหลดแยกทีละรายการและไม่เคยถูกเขียนลง console หรือ URL
// =====================================================

(function () {
    'use strict';

    const page = document.getElementById('safePage');
    if (!page) return;

    /** ทางลัดหา element ในหน้า */
    function $(id) {
        return document.getElementById(id);
    }

    const state = {
        question: '',
        hint: null,
        items: [],
        kind: 'all',
        search: '',
        editingId: 0,
        secondsLeft: null,
        timer: null,
        unlocking: false,
        secrets: new Map(),
        revealed: new Set(),
        copyTimers: new Map(),
    };

    const KINDS = [
        { key: 'all', label: 'ทั้งหมด' },
        { key: 'password', label: 'รหัสผ่าน' },
        { key: 'api_key', label: 'API key' },
        { key: 'other', label: 'อื่น ๆ' },
    ];

    /** แสดงหน้าจอเดียวจาก data-safe-screen แล้วซ่อนที่เหลือ */
    function showScreen(name) {
        page.querySelectorAll('[data-safe-screen]').forEach(screen => {
            screen.hidden = screen.dataset.safeScreen !== name;
        });
        $('safeLoading').hidden = true;
        page.setAttribute('aria-busy', 'false');
    }

    /** หยุดตัวนับเวลาก่อนล็อกเอง */
    function stopTicker() {
        if (state.timer !== null) {
            clearInterval(state.timer);
            state.timer = null;
        }
    }

    /** เขียนเวลาที่เหลือบนป้าย "เปิดอยู่" */
    function renderOpenTag() {
        if (state.secondsLeft === null) return;
        const minutes = Math.max(0, Math.ceil(state.secondsLeft / 60));
        $('safeOpenTag').textContent = 'เปิดอยู่ · ล็อกเองใน ' + minutes + ' นาที';
    }

    /** เริ่มนับถอยหลังจากวินาทีที่เซิร์ฟเวอร์บอก */
    function startTicker() {
        stopTicker();
        renderOpenTag();
        state.timer = setInterval(() => {
            if (state.secondsLeft === null) return;
            state.secondsLeft -= 1;
            if (state.secondsLeft <= 0) {
                state.secondsLeft = 0;
                showLocked();
                return;
            }
            renderOpenTag();
        }, 1000);
    }

    /** เซิร์ฟเวอร์เลื่อนเวลาให้ 15 นาทีทุกครั้งที่ใช้ตู้สำเร็จ */
    function noteActivity(seconds) {
        state.secondsLeft = Number(seconds) > 0 ? Number(seconds) : 900;
        renderOpenTag();
        if (!$('safePage').querySelector('[data-safe-screen="list"]').hidden) startTicker();
    }

    /** ตัดช่องว่างหน้า-หลัง */
    function trimmed(value) {
        return String(value ?? '').trim();
    }

    /** เอาเฉพาะตัวเลข 6 หลัก */
    function onlyDigits(value) {
        return String(value ?? '').replace(/\D/g, '').slice(0, 6);
    }

    /** ระบายจุด PIN ตามความยาวที่พิมพ์ และขีดกรอบช่องถัดไป */
    function paintPin(root) {
        const length = root.querySelector('input').value.length;
        root.querySelectorAll('i').forEach((dot, index) => {
            dot.classList.toggle('on', index < length);
            dot.classList.toggle('now', index === length && length < 6);
        });
    }

    /** ช่อง PIN จริงที่ซ้อนอยู่บนจุดทั้งหก */
    function pinInput(rootId) {
        return $(rootId).querySelector('input');
    }

    /** เคลียร์ PIN และจุดทั้งหมด */
    function clearPin(rootId) {
        const root = $(rootId);
        root.classList.remove('bad');
        root.querySelector('input').value = '';
        paintPin(root);
    }

    /** โฟกัสช่อง PIN หลังหน้าจอเปิด */
    function focusPin(rootId) {
        setTimeout(() => {
            const input = pinInput(rootId);
            if (input && !input.disabled) input.focus();
        }, 60);
    }

    /** แสดงข้อความ PIN ผิดและล้างที่พิมพ์ไว้ */
    function showPinError(rootId, message) {
        const root = $(rootId);
        root.classList.add('bad');
        root.querySelector('input').value = '';
        paintPin(root);
        $('unlockMsg').textContent = message || 'PIN ไม่ถูก';
    }

    /** ผูกช่อง PIN กับจุด และเรียกเมื่อครบ 6 หลัก */
    function wirePin(rootId, onComplete) {
        const root = $(rootId);
        const input = root.querySelector('input');
        root.addEventListener('click', () => input.focus());
        input.addEventListener('input', () => {
            input.value = onlyDigits(input.value);
            root.classList.remove('bad');
            paintPin(root);
            if (input.value.length === 6 && typeof onComplete === 'function') onComplete(input.value);
        });
        paintPin(root);
    }

    /** เรียก API ของเซฟ และพากลับหน้าล็อกเมื่อเซสชันหมดอายุ (423) */
    async function safeFetch(path, options = {}) {
        try {
            return await apiFetch(BASE_URL + path, options);
        } catch (error) {
            if (error.status === 423) showLocked();
            throw error;
        }
    }

    /** แปลงเวลาจากเซิร์ฟเวอร์เป็น Date (รองรับทั้ง ISO และ DATETIME ของ MySQL) */
    function parseUntil(value) {
        if (!value) return null;
        const text = String(value).trim();
        const date = new Date(text.includes('T') ? text : text.replace(' ', 'T'));
        return Number.isNaN(date.getTime()) ? null : date;
    }

    /** เวลา HH:MM ตามนาฬิกาของผู้ใช้ */
    function formatTime(date) {
        return String(date.getHours()).padStart(2, '0') + ':' + String(date.getMinutes()).padStart(2, '0');
    }

    /** ล้างรายการ ความลับที่แสดง กล่องแก้ไข และช่องค้นหา ออกจากหน้าเมื่อตู้ล็อก */
    function forgetUnlocked() {
        state.items = [];
        state.secrets.clear();
        state.revealed.clear();
        state.editingId = 0;

        $('safeKeys').innerHTML = '';
        $('safeSearch').value = '';
        state.search = '';
        $('safeTools').hidden = true;
        $('safeEmpty').hidden = true;

        if ($('safeItemModal').classList.contains('active')) closeModal('safeItemModal');
        $('safeItemForm').reset();
        $('safeItemSecret').value = '';
        $('safeItemSecret').type = 'password';
        $('safeSecretToggle').textContent = 'แสดง';
        $('safeItemError').textContent = '';
        $('safeItemError').hidden = true;
    }

    /** เปิดหน้าตั้งค่าครั้งแรก */
    function showSetup() {
        stopTicker();
        forgetUnlocked();
        showScreen('setup');
        $('setupError').hidden = true;
        ['setupPin', 'setupPinConfirm'].forEach(clearPin);
        $('setupQuestion').value = '';
        $('setupAnswer').value = '';
        $('setupHint').value = '';
        focusPin('setupPin');
    }

    /** เปิดหน้าใส่ PIN */
    function showLocked() {
        stopTicker();
        forgetUnlocked();
        state.secondsLeft = null;
        showScreen('locked');
        $('unlockMsg').textContent = '';
        clearPin('unlockPin');
        focusPin('unlockPin');
    }

    /** เปิดหน้าพักหลังผิดหลายครั้ง พร้อมเวลาที่ลองใหม่ได้ */
    function showWaiting(until, message, kind) {
        stopTicker();
        forgetUnlocked();
        const date = until instanceof Date ? until : parseUntil(until);
        const text = String(message || '');
        $('safeWaitTitle').textContent = text.includes('1 ชั่วโมง') || kind === 'answer'
            ? 'พักก่อน 1 ชั่วโมง'
            : 'พักก่อน 15 นาที';
        $('safeWaitText').textContent = text !== ''
            ? text
            : (date
                ? (kind === 'pin' ? 'ใส่ PIN ผิด 5 ครั้งติดกัน ' : '') + 'ลองใหม่ได้ตอน ' + formatTime(date) + ' น.'
                : 'ลองใหม่ภายหลัง');
        showScreen('lockout');
    }

    /** เปิดหน้าลืม PIN ที่ขั้นตอบคำถาม */
    function showForgot() {
        stopTicker();
        showScreen('forgot');
        $('safeForgotQuestion').hidden = false;
        $('safeForgotPin').hidden = true;
        $('forgotQuestion').textContent = state.question || '';
        const hint = $('forgotHint');
        hint.textContent = state.hint ? 'คำใบ้: ' + state.hint : '';
        hint.hidden = !state.hint;
        $('forgotAnswer').value = '';
        $('forgotError').hidden = true;
        ['recoverPin', 'recoverPinConfirm'].forEach(clearPin);
        setTimeout(() => $('forgotAnswer').focus(), 60);
    }

    /** เปิดหน้ารายการที่ปลดล็อกแล้ว */
    function showList(seconds) {
        state.secondsLeft = Number(seconds) > 0 ? Number(seconds) : 900;
        state.secrets.clear();
        state.revealed.clear();
        showScreen('list');
        startTicker();
        loadItems().catch(error => {
            if (error.status !== 423) toast(error.message || 'โหลดรายการไม่ได้', 'danger');
        });
    }

    /** โหลดรายการทั้งหมด (ไม่มีความลับ) แล้ววาด */
    async function loadItems() {
        const data = await safeFetch('/api/safe/items');
        state.items = Array.isArray(data.items) ? data.items : [];
        state.secrets.clear();
        state.revealed.clear();
        noteActivity(900);
        renderItems();
    }

    /** ชื่อประเภทที่แสดงบนตราประทับ */
    function kindText(kind) {
        if (kind === 'password') return 'รหัสผ่าน';
        if (kind === 'api_key') return 'API KEY';
        return 'อื่น ๆ';
    }

    /** คลาสของตราประทับตามประเภท */
    function kindClass(kind) {
        if (kind === 'password') return 'pw';
        if (kind === 'api_key') return 'api';
        return 'other';
    }

    /** ข้อความบนปุ่มคัดลอกตามประเภท */
    function copyLabel(kind) {
        if (kind === 'password') return 'คัดลอกรหัส';
        if (kind === 'api_key') return 'คัดลอก key';
        return 'คัดลอก';
    }

    /** รายการที่ตรงกับช่องค้นหาและตัวกรองประเภท */
    function visibleItems() {
        const search = state.search.trim().toLowerCase();
        return state.items.filter(item => {
            if (state.kind !== 'all' && item.kind !== state.kind) return false;
            return search === '' || String(item.name || '').toLowerCase().includes(search);
        });
    }

    /** วาดชิปตัวกรองพร้อมจำนวนของแต่ละประเภท */
    function renderFilters() {
        $('safeKindFilter').innerHTML = KINDS.map(kind => {
            const count = kind.key === 'all'
                ? state.items.length
                : state.items.filter(item => item.kind === kind.key).length;
            const pressed = state.kind === kind.key ? 'true' : 'false';
            return '<button type="button" data-kind="' + kind.key + '" aria-pressed="' + pressed + '">'
                + escHtml(kind.label) + ' ' + count + '</button>';
        }).join('');
    }

    /** วาดแถวรายการ ป้ายกุญแจหนึ่งแถวต่อหนึ่งรายการ */
    function renderItems() {
        renderFilters();
        const items = visibleItems();
        const empty = state.items.length === 0;

        $('safeTools').hidden = empty;
        $('safeKeys').hidden = empty;
        $('safeEmpty').hidden = !empty;

        $('safeKeys').innerHTML = items.map(item => {
            const stamp = kindText(item.kind);
            const username = item.username ? '<span class="user">' + escHtml(item.username) + '</span>' : '';
            return '<li class="keytag" data-id="' + Number(item.id) + '">'
                + '<span class="hole" aria-hidden="true"></span>'
                + '<div><p class="name">' + escHtml(item.name) + '</p>'
                + '<div class="meta"><span class="stamp ' + kindClass(item.kind) + '">' + escHtml(stamp) + '</span>' + username + '</div></div>'
                + '<div class="acts">'
                + '<button class="btn btn-ghost btn-sm" type="button" data-act="copy">' + escHtml(copyLabel(item.kind)) + '</button>'
                + '<button class="btn btn-ghost btn-sm" type="button" data-act="edit" aria-label="แก้ไขรายการ">⋯</button>'
                + '</div>'
                + '<div class="secret"><code>••••••••••</code>'
                + '<button class="btn-link" type="button" data-act="reveal">แสดง</button>'
                + '<span class="copied" hidden></span></div>'
                + '</li>';
        }).join('');

        // เก็บรายการที่ผู้ใช้กด "แสดง" ไว้เมื่อมีการกรองหรือวาดใหม่
        state.revealed.forEach(id => {
            const row = keyRow(id);
            if (!row) return;
            const secret = state.secrets.get(id);
            if (secret === undefined) return;
            row.querySelector('.secret code').textContent = secret;
            row.querySelector('[data-act="reveal"]').textContent = 'ซ่อน';
        });
    }

    /** แถวของรายการตาม id */
    function keyRow(id) {
        return $('safeKeys').querySelector('.keytag[data-id="' + Number(id) + '"]');
    }

    /** ดึงความลับของรายการ (แคชไว้ในหน่วยความจำของหน้านี้เท่านั้น) */
    async function getSecret(id) {
        if (state.secrets.has(id)) return state.secrets.get(id);
        const data = await safeFetch('/api/safe/items/' + Number(id) + '/secret');
        noteActivity(900);
        const secret = String(data.secret ?? '');
        state.secrets.set(id, secret);
        return secret;
    }

    /** แสดงหรือซ่อนค่าลับของรายการ */
    async function revealItem(id) {
        const row = keyRow(id);
        if (!row) return;
        const button = row.querySelector('[data-act="reveal"]');
        const code = row.querySelector('.secret code');

        if (state.revealed.has(id)) {
            state.revealed.delete(id);
            code.textContent = '••••••••••';
            button.textContent = 'แสดง';
            return;
        }

        button.disabled = true;
        try {
            const secret = await getSecret(id);
            state.revealed.add(id);
            code.textContent = secret;
            button.textContent = 'ซ่อน';
        } catch (error) {
            if (error.status !== 423) toast(error.message || 'เปิดความลับไม่ได้', 'danger');
        } finally {
            button.disabled = false;
        }
    }

    /** แสดงข้อความคัดลอกแล้ว และตั้งเวลาเขียนทับคลิปบอร์ดใน 30 วินาที */
    function showCopied(id) {
        const row = keyRow(id);
        if (!row) return;
        const label = row.querySelector('.copied');
        label.textContent = 'คัดลอกแล้ว ล้างใน 30 วิ';
        label.hidden = false;

        if (state.copyTimers.has(id)) clearTimeout(state.copyTimers.get(id));
        const timer = setTimeout(() => {
            if (navigator.clipboard) {
                try {
                    const cleared = navigator.clipboard.writeText('');
                    if (cleared && typeof cleared.catch === 'function') cleared.catch(() => {});
                } catch (error) {
                    // คลิปบอร์ดถูกปฏิเสธ: ปล่อยไว้ ไม่มีอะไรต้องแจ้งผู้ใช้
                }
            }
            label.hidden = true;
            state.copyTimers.delete(id);
        }, 30000);
        state.copyTimers.set(id, timer);
    }

    /** คัดลอกค่าลับของรายการลงคลิปบอร์ด */
    async function copyItem(id) {
        const row = keyRow(id);
        if (!row) return;
        const button = row.querySelector('[data-act="copy"]');
        button.disabled = true;
        try {
            const data = await safeFetch('/api/safe/items/' + Number(id) + '/secret');
            noteActivity(900);
            const secret = String(data.secret ?? '');
            state.secrets.set(id, secret);
            if (state.revealed.has(id)) row.querySelector('.secret code').textContent = secret;
            await navigator.clipboard.writeText(secret);
            showCopied(id);
        } catch (error) {
            if (error.status && error.status !== 423) toast(error.message, 'danger');
            else if (!error.status) toast('เบราว์เซอร์นี้ไม่อนุญาตให้คัดลอก', 'danger');
        } finally {
            button.disabled = false;
        }
    }

    /** เปิดกล่องเพิ่มหรือแก้ไขรายการ */
    function openEditor(id) {
        const item = state.items.find(entry => Number(entry.id) === Number(id));
        state.editingId = item ? Number(item.id) : 0;

        $('safeItemTitle').textContent = item ? 'แก้ไขรายการ' : 'เพิ่มรายการ';
        $('safeItemName').value = item ? item.name : '';
        $('safeItemUsername').value = item ? (item.username || '') : '';
        $('safeItemSecret').value = '';
        $('safeItemSecret').type = 'password';
        $('safeSecretToggle').textContent = 'แสดง';
        $('safeItemSecret').placeholder = item ? 'ไม่เปลี่ยน ปล่อยว่างไว้' : 'ค่าลับ';
        $('safeItemUrl').value = item ? (item.url || '') : '';
        $('safeItemNote').value = item ? (item.note || '') : '';
        $('safeItemDelete').hidden = !item;
        $('safeItemError').hidden = true;

        const kind = item ? item.kind : 'password';
        page.querySelectorAll('input[name="safeKind"]').forEach(radio => {
            radio.checked = radio.value === kind;
        });

        openModal('safeItemModal');
        setTimeout(() => $('safeItemName').focus(), 60);
    }

    /** แสดงข้อความผิดในกล่องรายการ */
    function showItemError(message) {
        $('safeItemError').textContent = message || 'บันทึกไม่ได้';
        $('safeItemError').hidden = false;
    }

    /** บันทึกรายการใหม่หรือการแก้ไข */
    async function saveItem(event) {
        event.preventDefault();

        const name = trimmed($('safeItemName').value);
        const kind = page.querySelector('input[name="safeKind"]:checked')?.value || 'password';
        const secret = $('safeItemSecret').value;
        const editing = state.editingId > 0;

        $('safeItemError').hidden = true;
        if (name === '') return showItemError('กรุณากรอกชื่อรายการ');
        if (!editing && secret === '') return showItemError('กรุณากรอกความลับ');

        const body = {
            name,
            kind,
            username: trimmed($('safeItemUsername').value),
            url: trimmed($('safeItemUrl').value),
            note: $('safeItemNote').value,
        };
        if (secret !== '') body.secret = secret;

        const submit = $('safeItemForm').querySelector('[type="submit"]');
        submit.disabled = true;
        try {
            if (editing) {
                await safeFetch('/api/safe/items/' + state.editingId, { method: 'PUT', body: JSON.stringify(body) });
            } else {
                await safeFetch('/api/safe/items', { method: 'POST', body: JSON.stringify(body) });
            }
            noteActivity(900);
            closeModal('safeItemModal');
            toast('บันทึกแล้ว');
            await loadItems();
        } catch (error) {
            if (error.status === 423) {
                closeModal('safeItemModal');
            } else {
                showItemError(error.message);
            }
        } finally {
            submit.disabled = false;
        }
    }

    /** ลบรายการที่กำลังแก้ไข หลังผู้ใช้ยืนยันแล้ว */
    async function deleteItem() {
        if (state.editingId <= 0) return;
        const item = state.items.find(entry => Number(entry.id) === state.editingId);
        const name = item ? item.name : 'รายการนี้';
        const ok = await confirmAction('ลบ "' + name + '" ถาวร กู้คืนไม่ได้', 'ลบรายการ', 'ลบรายการ');
        if (!ok) return;

        const button = $('safeItemDelete');
        button.disabled = true;
        try {
            await safeFetch('/api/safe/items/' + state.editingId, { method: 'DELETE' });
            noteActivity(900);
            closeModal('safeItemModal');
            toast('ลบแล้ว');
            await loadItems();
        } catch (error) {
            if (error.status === 423) {
                closeModal('safeItemModal');
            } else {
                showItemError(error.message);
            }
        } finally {
            button.disabled = false;
        }
    }

    /** ตั้งตู้เซฟครั้งแรก */
    async function setupSafe() {
        const pin = pinInput('setupPin').value;
        const confirm = pinInput('setupPinConfirm').value;
        const question = trimmed($('setupQuestion').value);
        const answer = $('setupAnswer').value;
        const hint = trimmed($('setupHint').value);

        $('setupError').hidden = true;
        if (!/^\d{6}$/.test(pin)) return showSetupError('PIN ต้องเป็นตัวเลข 6 หลัก');
        if (pin !== confirm) return showSetupError('PIN ทั้งสองช่องไม่ตรงกัน');
        if (question === '') return showSetupError('กรุณากรอกคำถามกู้คืน');
        if (answer.trim() === '') return showSetupError('กรุณากรอกคำตอบกู้คืน');

        const button = $('setupSubmit');
        button.disabled = true;
        try {
            const data = await safeFetch('/api/safe/setup', {
                method: 'POST',
                body: JSON.stringify({ pin, pin_confirm: confirm, question, answer, hint }),
            });
            state.question = data.question || question;
            state.hint = data.hint || null;
            showList(data.seconds_left);
        } catch (error) {
            showSetupError(error.message);
        } finally {
            button.disabled = false;
        }
    }

    /** แสดงข้อความผิดในหน้าตั้งค่า */
    function showSetupError(message) {
        $('setupError').textContent = message || 'ตั้งตู้เซฟไม่ได้';
        $('setupError').hidden = false;
    }

    /** ปลดล็อกด้วย PIN 6 หลัก */
    async function tryUnlock(pin) {
        if (state.unlocking) return;
        state.unlocking = true;
        const input = pinInput('unlockPin');
        input.disabled = true;

        try {
            const data = await safeFetch('/api/safe/unlock', { method: 'POST', body: JSON.stringify({ pin }) });
            $('unlockMsg').textContent = '';
            state.unlocking = false;
            input.disabled = false;
            showList(data.seconds_left);
        } catch (error) {
            state.unlocking = false;
            input.disabled = false;
            if (error.status === 423) {
                showLocked();
            } else if (error.status === 429) {
                showWaiting(error.data?.until, error.message, 'pin');
            } else if (error.status === 422) {
                showPinError('unlockPin', error.message);
                focusPin('unlockPin');
            } else {
                $('unlockMsg').textContent = error.message || 'ปลดล็อกไม่ได้';
            }
        }
    }

    /** แสดงข้อความผิดในหน้าลืม PIN */
    function showForgotError(message) {
        $('forgotError').textContent = message || 'ตรวจคำตอบไม่ได้';
        $('forgotError').hidden = false;
    }

    /** ตรวจคำตอบกู้คืน แล้วเปิดขั้นตั้ง PIN ใหม่ */
    async function checkAnswer() {
        const answer = $('forgotAnswer').value;
        $('forgotError').hidden = true;
        if (answer.trim() === '') return showForgotError('กรุณากรอกคำตอบ');

        const button = $('forgotCheck');
        button.disabled = true;
        try {
            await safeFetch('/api/safe/recover/check', { method: 'POST', body: JSON.stringify({ answer }) });
            $('safeForgotQuestion').hidden = true;
            $('safeForgotPin').hidden = false;
            ['recoverPin', 'recoverPinConfirm'].forEach(clearPin);
            focusPin('recoverPin');
        } catch (error) {
            if (error.status === 429) {
                showWaiting(error.data?.until, error.message, 'answer');
            } else if (error.status === 423) {
                showLocked();
            } else {
                showForgotError(error.message);
            }
        } finally {
            button.disabled = false;
        }
    }

    /** ตั้ง PIN ใหม่หลังผ่านคำถามกู้คืน */
    async function recoverPin() {
        const pin = pinInput('recoverPin').value;
        const confirm = pinInput('recoverPinConfirm').value;

        $('forgotError').hidden = true;
        if (!/^\d{6}$/.test(pin)) return showForgotError('PIN ต้องเป็นตัวเลข 6 หลัก');
        if (pin !== confirm) return showForgotError('PIN ทั้งสองช่องไม่ตรงกัน');

        const button = $('recoverSubmit');
        button.disabled = true;
        try {
            const data = await safeFetch('/api/safe/recover/pin', {
                method: 'POST',
                body: JSON.stringify({ pin, pin_confirm: confirm }),
            });
            showList(data.seconds_left);
        } catch (error) {
            if (error.status === 423) {
                showLocked();
            } else if (error.status === 429) {
                showWaiting(error.data?.until, error.message, 'answer');
            } else {
                showForgotError(error.message);
            }
        } finally {
            button.disabled = false;
        }
    }

    /** ล้างตู้เซฟทั้งบัญชีหลังผู้ใช้ยืนยัน */
    async function resetSafe() {
        const ok = await confirmAction('ล้างตู้เซฟจะลบทุกรายการถาวร กู้คืนไม่ได้', 'ล้างตู้เซฟ', 'ล้างตู้เซฟ', 'danger');
        if (!ok) return;

        forgetUnlocked();
        try {
            await safeFetch('/api/safe/reset', { method: 'POST', body: JSON.stringify({ confirm: true }) });
            toast('ล้างตู้เซฟแล้ว');
            showSetup();
        } catch (error) {
            if (error.status !== 423) toast(error.message || 'ล้างตู้เซฟไม่ได้', 'danger');
        }
    }

    /** ล็อกตู้ทันทีแล้วกลับหน้าใส่ PIN */
    async function lockSafe() {
        try {
            await safeFetch('/api/safe/lock', { method: 'POST', body: JSON.stringify({}) });
            showLocked();
        } catch (error) {
            if (error.status !== 423) toast(error.message || 'ล็อกไม่ได้', 'danger');
        }
    }

    /** จัดการปุ่มในแถวรายการ (แสดง/ซ่อน คัดลอก แก้ไข) */
    function handleKeyClick(event) {
        const button = event.target.closest('[data-act]');
        if (!button) return;
        const row = button.closest('.keytag');
        if (!row) return;
        const id = Number(row.dataset.id);

        if (button.dataset.act === 'reveal') revealItem(id);
        else if (button.dataset.act === 'copy') copyItem(id);
        else if (button.dataset.act === 'edit') openEditor(id);
    }

    /** สลับการแสดงค่าลับในกล่องรายการ */
    function toggleEditorSecret() {
        const input = $('safeItemSecret');
        const show = input.type === 'password';
        input.type = show ? 'text' : 'password';
        $('safeSecretToggle').textContent = show ? 'ซ่อน' : 'แสดง';
    }

    /** อ่านสถานะแล้วพาไปหน้าจอที่ถูกต้อง */
    async function fetchStatus() {
        try {
            const status = await safeFetch('/api/safe/status');
            state.question = status.question || '';
            state.hint = status.hint || null;

            if (!status.setup) {
                showSetup();
                return;
            }
            if (status.unlocked) {
                showList(status.seconds_left);
                return;
            }

            const until = parseUntil(status.pin_locked_until);
            if (until && until.getTime() > Date.now()) {
                showWaiting(until, null, 'pin');
                return;
            }
            showLocked();
        } catch (error) {
            if (error.status !== 423) {
                $('safeLoading').textContent = error.message || 'โหลดตู้เซฟไม่ได้';
                toast(error.message || 'โหลดตู้เซฟไม่ได้', 'danger');
            }
        }
    }

    /** ผูกเหตุการณ์ทั้งหมดของหน้า แล้วโหลดสถานะครั้งแรก */
    function init() {
        wirePin('setupPin', () => focusPin('setupPinConfirm'));
        wirePin('setupPinConfirm');
        wirePin('unlockPin', tryUnlock);
        wirePin('recoverPin', () => focusPin('recoverPinConfirm'));
        wirePin('recoverPinConfirm');

        $('setupSubmit').addEventListener('click', setupSafe);
        $('safeLock').addEventListener('click', lockSafe);
        $('safeAdd').addEventListener('click', () => openEditor(0));
        $('safeEmptyAdd').addEventListener('click', () => openEditor(0));
        $('safeItemDelete').addEventListener('click', deleteItem);
        $('safeSecretToggle').addEventListener('click', toggleEditorSecret);
        $('safeItemForm').addEventListener('submit', saveItem);

        $('forgotLink').addEventListener('click', showForgot);
        $('waitForgotLink').addEventListener('click', showForgot);
        $('forgotBack').addEventListener('click', showLocked);
        $('forgotCheck').addEventListener('click', checkAnswer);
        $('recoverSubmit').addEventListener('click', recoverPin);
        $('resetSafe').addEventListener('click', resetSafe);

        $('safeSearch').addEventListener('input', event => {
            state.search = event.target.value;
            renderItems();
        });
        $('safeKindFilter').addEventListener('click', event => {
            const button = event.target.closest('button[data-kind]');
            if (!button) return;
            state.kind = button.dataset.kind;
            renderItems();
        });
        $('safeKeys').addEventListener('click', handleKeyClick);

        fetchStatus();
    }

    init();
})();
