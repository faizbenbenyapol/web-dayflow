#!/usr/bin/env node
// Drives the app's frame in a real browser: the index tabs and sub-tabs, the
// command palette, the quick-add sheet and the phone's bottom tabs. PHP tests cannot see any of this, and
// it is where a broken data-act or a renamed id fails silently.
//
//   node scripts/e2e-shell.mjs [--base http://localhost:8080]
//
// Signs in as the account scripts/seed-screenshots.php creates, adds a task, a
// quick note and an expense through the sheet, checks each arrived through the
// API, and deletes what it made. Exits 1 on the first failed check.

import { Cdp, Tab, accountPassword, launch, openPage, signIn, sleep } from './screenshots.mjs';

const BASE = (process.argv.includes('--base') ? process.argv[process.argv.indexOf('--base') + 1] : 'http://localhost:8080').replace(/\/$/, '');
const STAMP = 'e2e-' + Date.now().toString(36);

let checks = 0;
function check(condition, label, detail = '') {
    checks++;
    if (!condition) throw new Error(`ล้มเหลว: ${label}${detail ? ' — ' + detail : ''}`);
    console.log('  ok  ' + label);
}

/** Fills a field the way typing would: the value, then the events a page listens for. */
const fill = (tab, selector, value) => tab.eval(`(() => {
    const el = document.querySelector(${JSON.stringify(selector)});
    el.value = ${JSON.stringify(value)};
    el.dispatchEvent(new Event('input', { bubbles: true }));
    el.dispatchEvent(new Event('change', { bubbles: true }));
    return true;
})()`);

const click = (tab, selector) => tab.eval(`(() => { const el = document.querySelector(${JSON.stringify(selector)}); if (!el) return false; el.click(); return true; })()`);

async function key(tab, text, modifiers = 0) {
    for (const type of ['keyDown', 'keyUp']) {
        // Enter needs its character, or a form never sees the keypress that submits it.
        const typed = text === 'Enter' && type === 'keyDown' ? { text: String.fromCharCode(13), unmodifiedText: String.fromCharCode(13) } : {};
        await tab.send('Input.dispatchKeyEvent', { type, key: text, code: text === 'Enter' ? 'Enter' : 'Key' + text.toUpperCase(), modifiers, windowsVirtualKeyCode: text === 'Enter' ? 13 : text.toUpperCase().charCodeAt(0), ...typed });
    }
}

const api = (tab, path, options = {}) => tab.eval(`(async () => {
    const csrf = document.querySelector('meta[name="csrf-token"]').content;
    const res = await fetch(${JSON.stringify(BASE)} + ${JSON.stringify(path)}, {
        credentials: 'same-origin',
        ...${JSON.stringify(options)},
        headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf },
    });
    return { status: res.status, body: await res.json().catch(() => null) };
})()`);

async function main() {
    const { cdp, stop } = await launch();
    const made = { tasks: [], finance: [], todos: [], events: [], subs: [], stocks: [], bookmarks: [], foods: [], workouts: [], skills: [], notes: [], files: [], appShares: [], projects: [], focus: [] };
    let tab;

    try {
        tab = new Tab(cdp, await openPage(cdp));
        // The test server runs on UTC; a browser on another clock disagrees with it
        // about what "today" is for part of every day, which fails the Today checks.
        await tab.send('Emulation.setTimezoneOverride', { timezoneId: process.env.E2E_TZ || 'UTC' });
        await signIn(tab, accountPassword());

        // ---------- desktop: index tabs, sub-tabs and palette ----------
        console.log('Desktop');
        await tab.viewport({ width: 1366, height: 900, mobile: false });
        await tab.goto(BASE + '/tasks');
        await tab.settle();

        check(await tab.eval(`document.querySelectorAll('#appFlags .flag').length`) === 5, 'five index tabs');
        check(await tab.eval(`getComputedStyle(document.getElementById('appFlags')).position`) !== 'fixed', 'they sit along the top');
        check(await tab.eval(`document.querySelector('#appFlags [aria-current="page"]')?.dataset.place`) === 'work', 'the open place is marked');
        check(await tab.eval(`document.documentElement.dataset.place`) === 'work', 'the page takes the pastel of its place');
        check(await tab.eval(`[...document.querySelectorAll('.subnav-link')].map(a => a.textContent.trim()).join(',')`) === 'งาน,โปรเจค,แพลนเนอร์', 'the sub-tabs are the pages in work');
        check(await tab.eval(`document.querySelector('.subnav-link[aria-current="page"]')?.textContent.trim()`) === 'งาน', 'the open page is marked among them');
        check(await tab.eval(`getComputedStyle(document.querySelector('.fab')).display`) === 'none', 'the floating add is for phones only');

        await key(tab, 'k', 2); // Ctrl+K
        await sleep(300);
        check(await tab.eval(`!document.querySelector('.cmdk-backdrop').hidden`), 'Ctrl+K opens the palette');
        check(await tab.eval(`document.querySelector('.cmdk-item')?.textContent.includes('เพิ่มงาน')`), 'it offers "เพิ่มงาน" first');
        await key(tab, 'Enter');
        await sleep(400);
        check(await tab.eval(`document.getElementById('quickSheet').open`), 'choosing it opens the quick-add sheet');
        check(await tab.eval(`document.querySelector('.cmdk-backdrop').hidden`), 'and closes the palette');

        // ---------- the sheet: a task ----------
        console.log('Quick add');
        check(await tab.eval(`document.getElementById('qaTab-task').getAttribute('aria-selected')`) === 'true', 'it opens on the task tab');
        check(await tab.eval(`document.activeElement.id`) === 'qaTaskTitle', 'the title field has focus');

        await click(tab, '#quickSubmit');
        await sleep(300);
        check(await tab.eval(`document.getElementById('quickStatus').textContent === 'พิมพ์งานก่อน'`), 'an empty title shows an error');
        check(await tab.eval(`document.getElementById('quickSheet').open`), 'and the sheet stays open');

        await fill(tab, '#qaTaskTitle', `ทดสอบ ${STAMP}`);
        await click(tab, '#quickSubmit');
        await sleep(900);
        check(await tab.eval(`document.getElementById('quickSheet').open`), 'a title sends and the sheet stays open');

        let list = await api(tab, '/api/tasks');
        // Tasks come back grouped by quadrant.
        const task = Object.values(list.body.quadrants || {}).flat().find(t => t.title === `ทดสอบ ${STAMP}`);
        check(!!task, 'the task reached the server');
        if (task) made.tasks.push(task.id);

        // ---------- capture from any page (task tab) ----------
        await tab.goto(BASE + '/bookmarks'); // a page that does not reload itself
        await tab.settle();
        await tab.eval(`window.openQuickAdd('note')`);
        await sleep(200);
        check(await tab.eval(`document.getElementById('qaPane-task').hidden`) === false, 'openQuickAdd("note") now opens the task tab');
        await fill(tab, '#qaTaskTitle', `จดจากหน้าอื่น ${STAMP}`);
        await key(tab, 'Enter');
        await sleep(800);
        check(await tab.eval(`document.getElementById('quickSheet').open`), 'Enter keeps the sheet open');
        check(await tab.eval(`document.activeElement.id`) === 'qaTaskTitle', 'the cursor stays in the input');
        check(await tab.eval(`document.getElementById('qaTaskTitle').value`) === '', 'the input is cleared');
        check(await tab.eval(`document.getElementById('quickStatus').textContent.includes('บันทึก')`), 'a success status is shown');
        list = await api(tab, '/api/tasks');
        const captured = Object.values(list.body.quadrants || {}).flat().find(t => t.title === `จดจากหน้าอื่น ${STAMP}`);
        check(!!captured && captured.quadrant === null, 'the task lands in the inbox by default');
        if (captured) made.tasks.push(captured.id);

        // Today chip sets the due date.
        await click(tab, 'input[name="qa_when"][value="today"]');
        await fill(tab, '#qaTaskTitle', `จดวันนี้ ${STAMP}`);
        await key(tab, 'Enter');
        await sleep(800);
        const serverToday = await tab.eval('document.documentElement.dataset.today');
        const todayCaptured = Object.values((await api(tab, '/api/tasks')).body.quadrants || {}).flat().find(t => t.title === `จดวันนี้ ${STAMP}`);
        check(!!todayCaptured && todayCaptured.due_date === serverToday, 'today chip sets due date to server today');
        if (todayCaptured) made.tasks.push(todayCaptured.id);

        // ---------- an expense ----------
        await tab.eval(`window.openQuickAdd('money')`);
        await sleep(600);
        check(await tab.eval(`document.querySelector('#quickSheet [role="tab"][aria-selected="true"]').dataset.kind`) === 'money', 'openQuickAdd("money") opens the money tab');
        check(await tab.eval(`document.getElementById('quickSubmit').textContent`) === 'บันทึกรายจ่าย', 'the button names what it does');
        await click(tab, 'input[name="type"][value="income"]');
        check(await tab.eval(`document.getElementById('quickSubmit').textContent`) === 'บันทึกรายรับ', 'switching to income renames it');
        await click(tab, 'input[name="type"][value="expense"]');
        await fill(tab, '#qaAmount', 'abc');
        await click(tab, '#quickSubmit');
        await sleep(300);
        check(await tab.eval(`!document.getElementById('quickStatus').hidden`), 'a non-number amount is refused');
        await fill(tab, '#qaAmount', '123.45');
        await fill(tab, '#qaDescription', `ทดสอบ ${STAMP}`);
        await click(tab, '#quickSubmit');
        await sleep(900);
        list = await api(tab, '/api/finance');
        const entry = (list.body.transactions || []).find(t => (t.description || '').includes(STAMP));
        check(!!entry, 'the expense reached the server', JSON.stringify(Object.keys(list.body || {})));
        if (entry) {
            made.finance.push(entry.id);
            check(Number(entry.amount) === 123.45 && entry.type === 'expense', 'with the amount and type typed');
        }

        // ---------- the Today page ----------
        console.log('Today');
        await tab.goto(BASE + '/');
        await tab.settle();

        check(await tab.eval(`document.querySelectorAll('[data-section]').length`) >= 6, 'the sections are on the page');
        check((await tab.eval(`document.querySelector('.today-title h1').textContent`)).includes(' ' + new Date().getDate() + ' '), 'the heading shows today\'s date');
        check(await tab.eval(`document.querySelectorAll('.sec.taped').length`) >= 6, 'every card carries its tape');
        check(await tab.eval(`document.querySelectorAll('.habit-tick.star-tick').length`) >= 1, 'habits are stars to stick on');
        check(await tab.eval(`document.querySelector('[aria-busy="true"]') === null`), 'every skeleton has been replaced');
        check(!(await tab.eval(`document.getElementById('todayTally').textContent`)).includes('undefined'), 'the summary line has no gaps');
        check(await tab.eval(`!!document.getElementById('todayError')`) === false, 'there is no error banner');
        check(await tab.eval(`document.querySelectorAll('.task-tick').length`) >= 1, 'tasks are listed');

        // Thai keyboard layout: the same physical N key produces 'ื'.
        await tab.eval(`document.getElementById('quickSheet')?.close()`);
        await sleep(200);
        await tab.send('Input.dispatchKeyEvent', { type: 'keyDown', key: 'ื', code: 'KeyN' });
        await tab.send('Input.dispatchKeyEvent', { type: 'keyUp', key: 'ื', code: 'KeyN' });
        await sleep(400);
        check(await tab.eval(`document.getElementById('quickSheet').open`), 'Thai-layout N key opens the quick-add sheet');
        await tab.eval(`document.getElementById('quickSheet').close()`);

        // Dvorak: the physical N key types b, which is not the shortcut; the key that types n (physical L) is.
        for (const [typed, code, opens] of [['b', 'KeyN', false], ['n', 'KeyL', true]]) {
            await sleep(200);
            await tab.send('Input.dispatchKeyEvent', { type: 'keyDown', key: typed, code });
            await tab.send('Input.dispatchKeyEvent', { type: 'keyUp', key: typed, code });
            await sleep(400);
            check(await tab.eval(`document.getElementById('quickSheet').open`) === opens, `Dvorak "${typed}" on ${code} ${opens ? 'opens' : 'does not open'} the quick-add sheet`);
            await tab.eval(`document.getElementById('quickSheet').close()`);
        }

        // A task: tick it, check the server, put it back.
        const firstTask = await tab.eval(`document.querySelector('.task-tick').closest('[data-task]').dataset.task`);
        await tab.eval(`document.querySelector('.task-tick').click()`);
        await sleep(700);
        check(await tab.eval(`document.querySelector('[data-task="${firstTask}"]').classList.contains('done')`), 'a ticked task is struck through');
        let tasks = await api(tab, '/api/tasks');
        check(Object.values(tasks.body.quadrants).flat().find(t => String(t.id) === firstTask)?.status === 'done', 'and is done on the server');
        await api(tab, `/api/tasks/${firstTask}`, { method: 'PUT', body: JSON.stringify({ status: 'open' }) });

        // A habit: the same.
        await tab.goto(BASE + '/');
        await tab.settle();
        const habitId = await tab.eval(`document.querySelector('.habit-tick:not(:checked)')?.closest('[data-habit]').dataset.habit`);
        check(!!habitId, 'a habit is waiting to be ticked');
        await tab.eval(`document.querySelector('[data-habit="${habitId}"] .habit-tick').click()`);
        await sleep(1200);
        check(await tab.eval(`document.querySelector('[data-habit="${habitId}"] .habit-tick').checked`), 'a ticked habit stays ticked after the refresh');
        await api(tab, `/api/habits/${habitId}/toggle`, { method: 'POST', body: '{}' });

        // A task typed into the line under the list.
        await tab.goto(BASE + '/');
        await tab.settle();
        await fill(tab, '#todayAddTask', `บนหน้าวันนี้ ${STAMP}`);
        await tab.eval(`document.getElementById('todayAddTask').focus()`);
        await key(tab, 'Enter');
        await sleep(1200);
        check(await tab.eval(`document.body.textContent.includes('บนหน้าวันนี้ ${STAMP}')`), 'a task typed under the list appears in it');
        tasks = await api(tab, '/api/tasks');
        const typed = Object.values(tasks.body.quadrants).flat().find(t => t.title === `บนหน้าวันนี้ ${STAMP}`);
        check(!!typed, 'and reached the server, due today');
        if (typed) made.tasks.push(typed.id);

        // Settings: hide the stocks section, see it go, bring it back.
        await tab.goto(BASE + '/settings');
        await tab.settle();
        await click(tab, '[data-tab="dashboard-config"]');
        check(await tab.eval(`document.querySelectorAll('#dashboardWidgetsList [data-widget-key]').length`) === 9, 'settings lists all nine sections');
        await tab.eval(`document.getElementById('chk_stocks').checked = false`);
        await click(tab, '#btnSaveDashboardCustomization');
        await sleep(1800);
        await tab.goto(BASE + '/');
        await tab.settle();
        check(await tab.eval(`document.querySelector('[data-section="stocks"]') === null`), 'a hidden section is gone from the page');

        await tab.goto(BASE + '/settings');
        await tab.settle();
        await click(tab, '[data-tab="dashboard-config"]');
        // คืนทุกวิดเจ็ตให้เห็นหมด ไม่ใช่แค่ stocks — กันสถานะซ่อนค้างจากรอบก่อน
        // ทำให้ check ส่วนนิสัยบนหน้าวันนี้พังในรอบถัดไป
        await tab.eval(`[...document.querySelectorAll('#dashboardWidgetsList input[type="checkbox"]')].forEach(c => c.checked = true)`);
        await click(tab, '#btnSaveDashboardCustomization');
        await sleep(1800);
        await tab.goto(BASE + '/');
        await tab.settle();
        check(await tab.eval(`document.querySelector('[data-section="stocks"]') !== null`), 'and comes back when switched on');

        // ---------- phase 5A: the everyday pages ----------
        console.log('Tasks');
        await tab.goto(BASE + '/tasks');
        await tab.settle();
        check(await tab.eval(`document.querySelectorAll('#matrixGrid .quadrant').length`) === 4, 'four boxes inside the matrix');
        check(await tab.eval(`(() => { const i = document.getElementById('inbox'), g = document.getElementById('matrixGrid'); return !!i && !!g && i.getBoundingClientRect().top >= g.getBoundingClientRect().bottom; })()`), 'the inbox box sits below the four boxes (REQ-8)');
        check(await tab.eval(`document.querySelectorAll('.task-item').length`) >= 1, 'tasks are listed');
        check(!(await tab.eval(`document.getElementById('tasksTally').textContent`)).includes('กำลัง'), 'the summary line is filled');

        await fill(tab, '.quick-add[data-quadrant="2"]', `ช่อง ${STAMP}`);
        await tab.eval(`document.querySelector('.quick-add[data-quadrant="2"]').focus()`);
        await key(tab, 'Enter');
        await sleep(1200);
        check(await tab.eval(`document.getElementById('q2-list').textContent.includes('ช่อง ${STAMP}')`), 'a task typed under a box lands in that box');
        const boxed = Object.values((await api(tab, '/api/tasks')).body.quadrants).flat().find(t => t.title === `ช่อง ${STAMP}`);
        check(boxed?.quadrant === 2, 'and is saved with that box\'s priority');
        if (boxed) made.tasks.push(boxed.id);

        await tab.eval(`[...document.querySelectorAll('.task-title')].find(b => b.textContent === 'ช่อง ${STAMP}').click()`);
        await sleep(400);
        check(await tab.eval(`document.getElementById('editTaskModal').classList.contains('active')`), 'clicking a title opens the edit dialog');
        const editValue = await tab.eval(`document.getElementById('editTaskTitle').value`);
        check(editValue === `ช่อง ${STAMP}`, 'filled with that task', JSON.stringify(editValue));
        check(await tab.eval(`!!document.querySelector('label[for="editTaskTitle"]')`), 'its fields have labels');
        await tab.eval(`document.querySelector('#editTaskModal [data-close-modal]').click()`);

        console.log('Planner');
        // A browser clock on another day than the server. UTC+14 and UTC-11 are 25 hours apart, so they are
        // never on the same date and the server's day matches at most one of them, whatever its time zone.
        // Choosing by the UTC hour assumed a UTC server and failed on Bangkok time from midnight to 7am.
        let plannerDay;
        for (const timezoneId of ['Pacific/Kiritimati', 'Pacific/Pago_Pago']) {
            await tab.send('Emulation.setTimezoneOverride', { timezoneId });
            await tab.goto(BASE + '/planner');
            await tab.settle();
            plannerDay = await tab.eval(`({ server: document.documentElement.dataset.today, local: new Date().getDate(),
                today: document.querySelector('.calendar-cell.today .calendar-day-number')?.textContent, sheet: document.getElementById('dayNum').textContent })`);
            if (plannerDay.local !== Number(plannerDay.server.slice(8))) break;
        }
        check(plannerDay.local !== Number(plannerDay.server.slice(8)), 'the browser clock is on another day than the server', JSON.stringify(plannerDay));
        check(plannerDay.today === String(Number(plannerDay.server.slice(8))), 'the grid marks the server\'s today', JSON.stringify(plannerDay));
        check(plannerDay.sheet === plannerDay.today, 'and the day sheet opens on it', JSON.stringify(plannerDay));
        await tab.send('Emulation.setTimezoneOverride', { timezoneId: process.env.E2E_TZ || 'UTC' });
        await tab.goto(BASE + '/planner');
        await tab.settle();
        check(await tab.eval(`document.querySelectorAll('.calendar-cell').length`) >= 35, 'the month grid is drawn');
        check(await tab.eval(`document.querySelectorAll('.calendar-cell.today').length`) <= 1, 'at most one cell is today');
        check(await tab.eval(`document.querySelector('.calendar-cell').tagName`) === 'BUTTON', 'each day is a button');
        await tab.eval(`document.querySelectorAll('.calendar-cell:not(.other-month)')[14].click()`);
        await sleep(300);
        check(await tab.eval(`document.getElementById('dayNum').textContent`) === '15', 'picking a day turns the sheet to it');

        await fill(tab, '#todoInput', `ทำ ${STAMP}`);
        await tab.eval(`document.getElementById('todoInput').focus()`);
        await key(tab, 'Enter');
        await sleep(1000);
        check(await tab.eval(`document.getElementById('dayTodos').textContent.includes('${STAMP}')`), 'a to-do typed on the sheet is listed');
        const stamp15 = await tab.eval(`document.querySelectorAll('.calendar-cell:not(.other-month)')[14].getAttribute('aria-label')`);
        const todoDate = new Date(); todoDate.setDate(15);
        const iso15 = todoDate.getFullYear() + '-' + String(todoDate.getMonth() + 1).padStart(2, '0') + '-15';
        const todo = ((await api(tab, `/api/planner/todos?date=${iso15}`)).body.todos || []).find(t => t.title === `ทำ ${STAMP}`);
        check(!!todo, 'and saved on that day', stamp15);
        if (todo) made.todos.push(todo.id);

        await click(tab, '[data-act="openAddEvent"]');
        await sleep(300);
        check(await tab.eval(`document.getElementById('eventModal').classList.contains('active')`), '"เพิ่มกิจกรรม" opens the dialog');
        // ช่องวันที่จริงยังเก็บค่า YYYY-MM-DD แต่สิ่งที่คนเห็นเป็น วัน/เดือน/ปี ค.ศ.
        const eventStartDisplay = await tab.eval(`document.getElementById('eventStart-display')?.value || ''`);
        check(/^\d{2}\/\d{2}\/\d{4} 08:00$/.test(eventStartDisplay), 'the start date is shown as DD/MM/YYYY', eventStartDisplay);
        await fill(tab, '#eventRepeatUntil-display', '05/12/2026');
        check(await tab.eval(`document.getElementById('eventRepeatUntil').value`) === '2026-12-05', 'typing DD/MM/YYYY writes the native value');
        await tab.eval(`document.getElementById('eventRepeatUntil').value = '2026-12-07'`);
        check(await tab.eval(`document.getElementById('eventRepeatUntil-display').value`) === '07/12/2026', 'setting the native value redraws the visible field');
        await tab.eval(`document.getElementById('eventRepeatUntil').value = ''`);
        await click(tab, '.color-dot[aria-label="เขียว"]');
        check(await tab.eval(`document.getElementById('eventColor').value`) === '#10b981', 'a colour can be picked');
        check(await tab.eval(`document.querySelector('.color-dot[aria-label="เขียว"]').getAttribute('aria-checked')`) === 'true', 'and says it is chosen');
        await click(tab, '#eventAllDay');
        check(await tab.eval(`document.getElementById('dateOnlyFields').hidden === false && document.getElementById('dateTimeFields').hidden === true`), '"all day" swaps the time fields for a date');
        await fill(tab, '#eventTitle', `นัด ${STAMP}`);
        check(await tab.eval(`[...document.querySelectorAll('.event-remind-day:checked')].map(c => c.value).join(',')`) === '0,1', 'a new event is reminded today and a day before');
        await click(tab, '.event-remind-day[value="0"]');
        await click(tab, '.event-remind-day[value="7"]');
        await click(tab, '[data-act="saveEvent"]');
        await sleep(1200);
        check(await tab.eval(`document.getElementById('dayEvents').textContent.includes('${STAMP}')`), 'a saved event shows on the sheet');
        const ev = ((await api(tab, `/api/planner/events?year=${todoDate.getFullYear()}&month=${todoDate.getMonth() + 1}`)).body.events || []).find(e => e.title === `นัด ${STAMP}`);
        check(!!ev && ev.color === '#10b981', 'with the colour that was picked');
        check(!!ev && ev.remind_days === '1,7', 'and the reminder days that were ticked', JSON.stringify(ev?.remind_days));
        if (ev) made.events.push(ev.id);

        console.log('Habits');
        await tab.goto(BASE + '/habits');
        await tab.settle();
        check(await tab.eval(`document.querySelectorAll('.habit-table tbody tr').length`) >= 1, 'habits are listed as rows');
        check(await tab.eval(`document.querySelectorAll('.habit-table thead th').length`) === 8, 'with a column for each day');
        check(await tab.eval(`document.querySelectorAll('.habit-cell.is-today').length`) >= 1, 'today\'s column is marked');
        check(await tab.eval(`[...document.querySelectorAll('.habit-cell.future input')].every(i => i.disabled)`), 'days to come cannot be ticked');

        const habitBox = await tab.eval(`(() => { const i = document.querySelector('.habit-cell.is-today input'); return { id: i.dataset.habit, was: i.checked }; })()`);
        await tab.eval(`document.querySelector('.habit-cell.is-today input').click()`);
        await sleep(1000);
        const habitsNow = (await api(tab, '/api/habits')).body.habits.find(h => String(h.id) === habitBox.id);
        check(Boolean(Number(habitsNow.completed_today)) === !habitBox.was, 'ticking today\'s box is saved');
        await tab.eval(`document.querySelector('.habit-cell.is-today input').click()`);
        await sleep(800);

        const label = await tab.eval(`document.getElementById('weekLabel').textContent`);
        await click(tab, '#weekPrev');
        await sleep(700);
        check(await tab.eval(`document.getElementById('weekLabel').textContent`) !== label, 'the previous week has its own dates');
        check(await tab.eval(`document.getElementById('weekToday').hidden`) === false, 'and a way back');
        await click(tab, '#weekToday');
        await sleep(700);
        check(await tab.eval(`document.getElementById('weekToday').hidden`) === true, 'back on this week the button goes away');

        console.log('Focus');
        await tab.goto(BASE + '/focus');
        await tab.eval(`localStorage.removeItem('dayflow.focus')`);
        await tab.goto(BASE + '/focus');
        await tab.settle();
        check(await tab.eval(`document.getElementById('timerDisplay').textContent`) === '25:00', 'the timer waits at 25:00');
        await click(tab, '#btnStartStop');
        await sleep(2400);
        const running = await tab.eval(`document.getElementById('timerDisplay').textContent`);
        check(running !== '25:00' && running.startsWith('24:'), 'it counts down');
        check((await tab.eval(`document.title`)).includes(running.slice(0, 2)), 'the countdown is in the tab title');
        check(await tab.eval(`document.getElementById('btnStartStop').textContent`) === 'หยุดชั่วคราว', 'the one button now says how to stop');

        await tab.goto(BASE + '/focus');
        await tab.settle();
        check(await tab.eval(`document.getElementById('btnStartStop').textContent`) === 'หยุดชั่วคราว', 'a reload does not lose a running timer');
        check(await tab.eval(`document.getElementById('timerDisplay').textContent`).then(t => t.startsWith('24:')), 'and it kept the time');
        await click(tab, '#btnStartStop');
        check(await tab.eval(`document.getElementById('btnStartStop').textContent`) === 'จับเวลาต่อ', 'stopping offers to carry on');
        check(await tab.eval(`localStorage.getItem('dayflow.focus')`) === null, 'a stopped timer is not remembered');
        await click(tab, '#btnResetTimer');
        check(await tab.eval(`document.getElementById('timerDisplay').textContent`) === '25:00', 'start over returns to 25:00');

        // Log a short focus session so the review chart has data to draw.
        const focusSession = await api(tab, '/api/focus', {
            method: 'POST',
            body: JSON.stringify({ type: 'work', duration_min: 5, title: `โฟกัส ${STAMP}` })
        });
        check(focusSession.status === 201, 'a focus session can be logged for the review chart');
        if (focusSession.body?.id) made.focus.push(focusSession.body.id);

        console.log('Inbox');
        await tab.goto(BASE + '/quick-notes');
        await tab.settle();
        check(await tab.eval(`location.pathname`) === '/tasks', '/quick-notes redirects to /tasks');
        check(await tab.eval(`!!document.getElementById('inbox')`), 'the inbox box is present after the redirect');

        await fill(tab, '.quick-add[data-quadrant="0"]', `ไม่ลืม ${STAMP}`);
        await tab.eval(`document.querySelector('.quick-add[data-quadrant="0"]').focus()`);
        await key(tab, 'Enter');
        await sleep(1500);
        // กล่อง inbox แสดงได้ทีละ 8 งานเก่าก่อน (INBOX_MAX) เมื่องานสะสมเยอะ
        // งานที่เพิ่งพิมพ์อยู่หลังปุ่ม "แสดงอีก" — กดขยายก่อนยืนยันตามที่ผู้ใช้จริงต้องทำ
        if (!(await tab.eval(`document.getElementById('q0-list').textContent.includes('${STAMP}')`))) {
            await click(tab, '[data-act="expandInbox"]');
            await sleep(500);
        }
        check(await tab.eval(`document.getElementById('q0-list').textContent.includes('${STAMP}')`), 'a typed line joins the inbox');
        const inboxTask = Object.values((await api(tab, '/api/tasks')).body.quadrants || {}).flat().find(t => t.title === `ไม่ลืม ${STAMP}`);
        check(!!inboxTask && inboxTask.quadrant === null, 'and is saved under key 0 with quadrant null');
        if (inboxTask) made.tasks.push(inboxTask.id);

        if (await tab.eval(`!!document.querySelector('#q0-list .inbox-more')`)) {
            await click(tab, '#q0-list .inbox-more');
            await sleep(300);
        }
        await tab.eval(`document.querySelector('#q0-list .task-item[data-id="${inboxTask.id}"] .task-checkbox').click()`);
        await sleep(900);
        check(await tab.eval(`document.querySelector('#q0-list .task-item[data-id="${inboxTask.id}"] .task-checkbox').checked`), 'a ticked inbox task stays ticked after the list redraws');
        check(await tab.eval(`document.querySelector('#q0-list .task-item[data-id="${inboxTask.id}"]').classList.contains('done')`), 'the item has the done class');

        // ---------- the money pages ----------
        console.log('Finance');
        await tab.viewport({ width: 1366, height: 900, mobile: false });
        await tab.goto(BASE + '/finance');
        await tab.settle();
        const monthBefore = await tab.eval(`document.getElementById('monthLabel').textContent`);
        await click(tab, '#monthPrev');
        await sleep(500);
        check(await tab.eval(`document.getElementById('monthLabel').textContent`) !== monthBefore, 'the month arrow moves the month');
        check(await tab.eval(`!document.getElementById('monthNow').hidden`), 'and offers a way back to this month');
        await click(tab, '#monthNow');
        await sleep(500);
        check(await tab.eval(`document.getElementById('monthLabel').textContent`) === monthBefore, '"กลับมาเดือนนี้" returns');

        await click(tab, 'input[name="qaType"][value="income"]');
        await sleep(200);
        check(await tab.eval(`document.getElementById('qaSubmit').textContent`) === 'บันทึกรายรับ', 'switching to income renames the finance button');
        await fill(tab, '#finAmount', '123.45');
        await fill(tab, '#qaDesc', `รับทดสอบ ${STAMP}`);
        await click(tab, '#qaSubmit');
        await sleep(1200);
        check(await tab.eval(`document.getElementById('transactionList').textContent.includes(${JSON.stringify(`รับทดสอบ ${STAMP}`)})`), 'an entry added on the line appears in the list');
        const monthList = await api(tab, '/api/finance?month=' + new Date().toISOString().slice(0, 7));
        const money = (monthList.body.transactions || []).find(t => (t.description || '') === `รับทดสอบ ${STAMP}`);
        check(!!money && money.type === 'income', 'it reached the server as income', JSON.stringify(money));
        if (money) made.finance.push(money.id);

        await click(tab, '#typeFilter [data-type="expense"]');
        await sleep(500);
        check(await tab.eval(`document.querySelector('#typeFilter [data-type="expense"]').getAttribute('aria-pressed')`) === 'true', 'the expense filter is pressed');
        check(await tab.eval(`!document.getElementById('transactionList').textContent.includes(${JSON.stringify(`รับทดสอบ ${STAMP}`)})`), 'and the income entry is filtered out');

        console.log('Subscriptions');
        await tab.goto(BASE + '/subscriptions');
        await tab.settle();
        check(await tab.eval(`document.querySelectorAll('.sub-band').length`) >= 1, 'the charges are grouped in bands');
        await click(tab, '[data-act="openAddSub"]');
        await sleep(300);
        check(await tab.eval(`document.getElementById('subModal').classList.contains('active')`), 'the add button opens the form');
        await click(tab, '[data-act="saveSub"]');
        await sleep(200);
        check(await tab.eval(`!document.getElementById('subError').hidden`), 'saving it empty shows an error in the form');
        await fill(tab, '#subName', `รายการ ${STAMP}`);
        await fill(tab, '#subAmount', '99');
        check(await tab.eval(`[...document.querySelectorAll('.sub-remind-day:checked')].map(c => c.value).join(',')`) === '1,3', 'a new charge is reminded one and three days before');
        await click(tab, '.sub-remind-day[value="7"]');
        await click(tab, '[data-act="saveSub"]');
        await sleep(900);
        check(await tab.eval(`document.getElementById('subGrid').textContent.includes(${JSON.stringify(STAMP)})`), 'a saved charge is listed');
        const subs = await api(tab, '/api/subscriptions');
        const sub = (subs.body.subscriptions || []).find(s => (s.name || '').includes(STAMP));
        check(!!sub, 'it reached the server');
        check(sub?.remind_days === '1,3,7' && Number(sub?.alert_days) === 7, 'with the ticked reminder days, highlighted from the earliest', JSON.stringify([sub?.remind_days, sub?.alert_days]));
        if (sub) made.subs.push(sub.id);

        console.log('Stocks');
        await tab.goto(BASE + '/stocks');
        await tab.settle();
        check(await tab.eval(`document.querySelectorAll('#stkUnifiedList tr').length`) >= 1, 'the holdings are listed');
        check(await tab.eval(`document.getElementById('stkTable').dataset.view`) === 'portfolio', 'the portfolio view shows its extra columns');
        await click(tab, '[data-main-tab="all"]');
        await sleep(200);
        check(await tab.eval(`document.getElementById('stkTable').dataset.view`) === 'list', 'another group hides them');
        check(await tab.eval(`document.querySelector('[data-main-tab="all"]').getAttribute('aria-selected')`) === 'true', 'and marks its tab selected');
        await click(tab, '[data-stk-tab="capital"]');
        await sleep(200);
        check(await tab.eval(`document.querySelector('[data-stk-panel="capital"]').hidden`) === false, 'a sub-tab opens its panel');
        check(await tab.eval(`document.querySelector('[data-stk-panel="transactions"]').hidden`) === true, 'and closes the other');
        await click(tab, '[data-stk-tab="chart"]');
        await sleep(600);
        check(await tab.eval(`document.getElementById('stkValueChart').getBoundingClientRect().height`) > 100, 'the chart has a size once its tab is open');
        await click(tab, '.metric-help');
        await sleep(300);
        check(await tab.eval(`document.getElementById('metricModal').classList.contains('active')`), 'a ratio heading opens its explanation');
        await tab.eval(`closeModal('metricModal')`);

        await click(tab, '[data-act="openAddStock"]');
        await sleep(300);
        await click(tab, '[data-act="saveStock"]');
        await sleep(200);
        check(await tab.eval(`!document.getElementById('stkError').hidden`), 'an empty trade shows an error in the form');
        await fill(tab, '#stkTicker', 'E2ETEST');
        await fill(tab, '#stkQty', '2');
        await fill(tab, '#stkPrice', '10');
        await click(tab, '[data-act="saveStock"]');
        await sleep(900);
        const trades = await api(tab, '/api/stocks?ticker=E2ETEST');
        const trade = (trades.body.transactions || [])[0];
        check(!!trade, 'a saved trade reached the server');
        if (trade) made.stocks.push(trade.id);
        await tab.eval(`document.querySelector('[data-stk-tab="transactions"]').click()`);
        check(await tab.eval(`document.getElementById('stkTxnList').textContent.includes('E2ETEST')`), 'and appears in the trades');

        // ---------- the notes pages ----------
        console.log('Review');
        await tab.goto(BASE + '/review');
        await tab.settle();
        check(await tab.eval(`document.querySelectorAll('#rvTasksBody .ledger tr').length`) >= 4, 'the task ledger is drawn');
        const weekRange = await tab.eval(`document.getElementById('reviewRange').textContent`);
        await click(tab, '#reviewPeriods [data-period="month"]');
        await sleep(700);
        check(await tab.eval(`document.getElementById('reviewRange').textContent`) !== weekRange, 'the month button changes the period');
        check(await tab.eval(`document.querySelector('#reviewPeriods [data-period="month"]').getAttribute('aria-pressed')`) === 'true', 'and is marked pressed');
        check(await tab.eval(`document.querySelectorAll('.rv-days li').length`) >= 28, 'the focus chart has a column for every day');

        console.log('Bookmarks');
        await tab.goto(BASE + '/bookmarks');
        await tab.settle();
        await click(tab, '[data-act="openBookmark"]');
        await sleep(300);
        await click(tab, '#bookmarkForm [type="submit"]');
        await sleep(200);
        check(await tab.eval(`!document.getElementById('bookmarkError').hidden`), 'an empty link shows an error in the form');
        await fill(tab, '#bookmarkName', `ลิงก์ ${STAMP}`);
        await fill(tab, '#bookmarkUrl', 'not a url');
        await click(tab, '#bookmarkForm [type="submit"]');
        await sleep(200);
        check(await tab.eval(`document.getElementById('bookmarkError').textContent.includes('http')`), 'a bad address is explained');
        await fill(tab, '#bookmarkUrl', 'https://example.com/e2e');
        await fill(tab, '#bookmarkCategory', 'e2e');
        await click(tab, '#bookmarkForm [type="submit"]');
        await sleep(900);
        check(await tab.eval(`document.getElementById('bookmarksGrid').textContent.includes(${JSON.stringify(STAMP)})`), 'a saved link is listed');
        const marks = await api(tab, '/api/bookmarks');
        const mark = (marks.body.bookmarks || []).find(b => b.title.includes(STAMP));
        check(!!mark, 'it reached the server');
        if (mark) made.bookmarks.push(mark.id);

        console.log('Food notes');
        await tab.goto(BASE + '/food-notes');
        await tab.settle();
        await click(tab, '[data-act="openAdd"]');
        await sleep(300);
        await click(tab, '[data-act="saveItem"]');
        await sleep(200);
        check(await tab.eval(`!document.getElementById('fnError').hidden`), 'an empty item shows an error in the form');
        await fill(tab, '#fnName', `อาหาร ${STAMP}`);
        await fill(tab, '#fnReaction', 'caution');
        await click(tab, '[data-act="saveItem"]');
        await sleep(900);
        check(await tab.eval(`document.getElementById('fnList').textContent.includes(${JSON.stringify(STAMP)})`), 'a saved item is listed');
        const foods = await api(tab, '/api/food-notes');
        const food = (foods.body.items || []).find(i => i.name.includes(STAMP));
        check(!!food && food.reaction === 'caution', 'it reached the server with its reaction');
        if (food) made.foods.push(food.id);
        await click(tab, '#fnTypeFilter [data-type="drink"]');
        await sleep(600);
        check(await tab.eval(`!document.getElementById('fnList').textContent.includes(${JSON.stringify(STAMP)})`), 'the drink filter hides a food');
        check(await tab.eval(`document.querySelector('#fnTypeFilter [data-type="drink"]').getAttribute('aria-pressed')`) === 'true', 'and is marked pressed');

        console.log('Exercise');
        await tab.goto(BASE + '/exercise');
        await tab.settle();
        const exLabel = await tab.eval(`document.getElementById('monthLabel').textContent`);
        await click(tab, '[data-act="moveMonth"][data-args="[-1]"]');
        await sleep(600);
        check(await tab.eval(`document.getElementById('monthLabel').textContent`) !== exLabel, 'the month arrow moves the month');
        await click(tab, '[data-act="moveMonth"][data-args="[1]"]');
        await sleep(600);
        await click(tab, '[data-act="openAddWorkout"]');
        await sleep(300);
        await click(tab, '[data-act="saveWorkout"]');
        await sleep(200);
        check(await tab.eval(`!document.getElementById('workoutError').hidden`), 'an empty workout shows an error in the form');
        await fill(tab, '#workoutType', `ทดสอบ ${STAMP}`);
        await fill(tab, '#workoutDuration', '20');
        await click(tab, '[data-act="saveWorkout"]');
        await sleep(900);
        check(await tab.eval(`document.getElementById('workoutList').textContent.includes(${JSON.stringify(STAMP)})`), 'a saved workout is listed');
        const works = await api(tab, '/api/exercise?limit=100');
        const work = (works.body.workouts || []).find(w => w.type.includes(STAMP));
        check(!!work, 'it reached the server');
        if (work) made.workouts.push(work.id);

        console.log('Skills');
        await tab.goto(BASE + '/skills');
        await tab.settle();
        check(await tab.eval(`getComputedStyle(document.getElementById('timerDisplay')).fontFamily.includes('Mono')`), 'the clock is set in the mono face');
        await click(tab, '#btnTimerToggle');
        await sleep(300);
        check(await tab.eval(`!document.getElementById('timerError').hidden`), 'starting without a skill explains what is missing');
        await click(tab, '[data-act="openSkillModal"]');
        await sleep(300);
        await fill(tab, '#skillName', `ทักษะ ${STAMP}`);
        await fill(tab, '#skillTargetHours', '50');
        await click(tab, '#skillForm [type="submit"]');
        await sleep(900);
        check(await tab.eval(`document.getElementById('skillsListContainer').textContent.includes(${JSON.stringify(STAMP)})`), 'a saved skill is listed with its goal');
        const skillList = await api(tab, '/api/skills');
        const skill = (skillList.body || []).find(s => s.name.includes(STAMP));
        check(!!skill, 'it reached the server');
        if (skill) {
            made.skills.push(skill.id);
            await fill(tab, '#timerSkillSelect', skill.id);
            await click(tab, '#btnTimerToggle');
            await sleep(1500);
            check(await tab.eval(`document.getElementById('btnTimerToggle').textContent.includes('หยุด')`), 'the button turns into a stop button');
            check(await tab.eval(`document.getElementById('timerDisplay').textContent !== '00:00:00'`), 'the clock counts');
            check(await tab.eval(`document.getElementById('timerSkillSelect').disabled`), 'the skill cannot be changed while it runs');
            await tab.goto(BASE + '/skills');
            await tab.settle();
            check(await tab.eval(`document.getElementById('timerDisplay').classList.contains('running')`), 'a reload finds the timer still running');
            await api(tab, '/api/skills/timer/stop', { method: 'POST' });
        }

        console.log('Notes');
        await tab.goto(BASE + '/notes');
        await tab.settle();
        check(await tab.eval(`document.querySelectorAll('#notesGrid .note-card').length`) >= 1, 'the notes are listed');
        await click(tab, '[data-act="openCreateNote"][data-args="[true]"]');
        await sleep(300);
        check(await tab.eval(`!document.getElementById('createNotePwGroup').hidden`), 'an encrypted note asks for a password');
        await click(tab, '#createNoteForm [type="submit"]');
        await sleep(200);
        check(await tab.eval(`!document.getElementById('createNoteError').hidden`), 'without one it shows an error in the form');
        await tab.eval(`closeModal('createNoteModal')`);
        await click(tab, '[data-act="openCreateNote"][data-args="[false]"]');
        await sleep(300);
        await fill(tab, '#createNoteTitle', `โน้ต ${STAMP}`);
        await click(tab, '#createNoteForm [type="submit"]');
        await sleep(1500);
        const editorPath = await tab.eval('location.pathname');
        check(/\/notes\/\d+$/.test(editorPath), 'a new note opens its editor');
        const newNoteId = Number(editorPath.split('/').pop());
        made.notes.push(newNoteId);
        await tab.settle();

        await click(tab, '.note-add button:nth-of-type(1)');
        await sleep(700);
        check(await tab.eval(`document.querySelectorAll('.block').length`) === 1, 'adding a text block shows it');
        check(await tab.eval(`document.activeElement.classList.contains('block-textarea')`), 'and puts the cursor in it');
        await fill(tab, '.block-textarea', `ข้อความ ${STAMP}`);
        await sleep(300);
        check(await tab.eval(`document.getElementById('saveStatus').textContent.includes('กำลังบันทึก')`), 'typing shows that a save is waiting');
        await sleep(1700);
        const saved = await api(tab, `/api/notes/${newNoteId}/blocks`);
        check((saved.body.blocks || []).some(b => (b.content || '').includes(STAMP)), 'the text was saved on its own');

        await click(tab, '.note-add button:nth-of-type(3)');
        await sleep(700);
        check(await tab.eval(`document.querySelectorAll('.block').length`) === 2, 'a checklist block can be added');
        await tab.eval(`document.querySelector('.block:last-child .checklist-add').click()`);
        await sleep(200);
        check(await tab.eval(`document.querySelectorAll('.block:last-child .checklist-row').length`) === 1, 'it takes a first item');
        await fill(tab, '.block:last-child .checklist-input', 'รายการแรก');
        await click(tab, '.block:last-child .checklist-box');
        await sleep(1700);
        const withList = await api(tab, `/api/notes/${newNoteId}/blocks`);
        const listBlock = (withList.body.blocks || []).find(b => b.type === 'checklist');
        check(!!listBlock && JSON.parse(listBlock.content)[0].checked === true, 'a ticked item is saved as ticked');

        await tab.eval(`document.getElementById('tagInput').focus()`);
        await fill(tab, '#tagInput', 'e2etag');
        await key(tab, 'Enter');
        await sleep(900);
        check(await tab.eval(`document.getElementById('noteTagList').textContent.includes('e2etag')`), 'a tag typed and entered becomes a chip');
        const tagged = await api(tab, '/api/notes');
        check((tagged.body.notes || []).some(n => n.id === newNoteId && (n.tags_list || '').includes('e2etag')), 'and is saved with the note');

        await click(tab, '.block:last-child [aria-label="ย้ายบล็อกขึ้น"]');
        await sleep(900);
        const moved = await api(tab, `/api/notes/${newNoteId}/blocks`);
        check((moved.body.blocks || [])[0].type === 'checklist', 'the move-up button reorders the blocks on the server');

        // ---------- the tools ----------
        console.log('Calculator');
        await tab.goto(BASE + '/calculator');
        await tab.settle();
        await fill(tab, '#calcDisplay', '2+3*4');
        await tab.eval(`document.querySelector('[data-action="equals"]').click()`);
        await sleep(200);
        check(await tab.eval(`document.getElementById('calcDisplay').value`) === '14', 'the pocket calculator works out 2+3*4 without eval');
        await fill(tab, '#calcDisplay', 'sqrt(16)+3!');
        await tab.eval(`document.querySelector('[data-action="equals"]').click()`);
        await sleep(200);
        check(await tab.eval(`document.getElementById('calcDisplay').value`) === '10', 'functions and factorials work');
        await fill(tab, '#calcDisplay', '2+*');
        await tab.eval(`document.querySelector('[data-action="equals"]').click()`);
        await sleep(200);
        check(await tab.eval(`document.getElementById('calcSubDisplay').textContent.includes('ผิดพลาด')`), 'a broken expression says so');
        check(await tab.eval(`document.querySelectorAll('.calc-history-item').length`) >= 2, 'worked-out sums go to the history');
        await click(tab, '#calcTabs [data-tab="percent"]');
        await sleep(200);
        check(await tab.eval(`document.querySelector('#calcTabs [data-tab="percent"]').getAttribute('aria-selected')`) === 'true', 'a tab marks itself selected');
        check(await tab.eval(`document.querySelector('.calc-panel.active').dataset.panel`) === 'percent', 'and shows its panel');
        await tab.eval(`document.querySelector('[data-calc="p1"]').value = '20'; document.querySelectorAll('[data-calc="p1"]')[1].value = '1500'; document.querySelectorAll('[data-calc="p1"]')[1].dispatchEvent(new Event('input', { bubbles: true }))`);
        await sleep(200);
        check(await tab.eval(`document.querySelector('[data-result="p1"]').textContent.includes('300')`), 'a percentage result is drawn as the figures are typed');
        check(await tab.eval(`(() => { const l = document.querySelector('.calc-panel.active .form-group label'); return !!l.htmlFor && document.getElementById(l.htmlFor) !== null; })()`), 'labels are tied to their fields');
        await fill(tab, '#calcSearch', 'BMI');
        await sleep(300);
        check(await tab.eval(`document.querySelectorAll('.calc-tool:not(.calc-hidden)').length`) >= 1, 'searching finds a tool on another tab');
        await fill(tab, '#calcSearch', '');

        console.log('AI assistant');
        await tab.goto(BASE + '/ai');
        await tab.settle();
        await click(tab, '.ai-tab[data-tab="keys"]');
        await sleep(500);
        check(await tab.eval(`document.getElementById('ai-pane-keys').hidden`) === false, 'the keys tab opens its pane');
        check(await tab.eval(`document.getElementById('ai-pane-generate').hidden`) === true, 'and hides the other');
        check(await tab.eval(`document.querySelectorAll('#aiKeysList .ai-key-row').length`) >= 1, 'a row for each service is listed');
        check(await tab.eval(`[...document.querySelectorAll('#aiKeysList input')].every(i => i.getAttribute('aria-label'))`), 'each key field has a label');
        await click(tab, '.ai-tab[data-tab="generate"]');
        await sleep(200);

        console.log('Transfer');
        await tab.goto(BASE + '/transfer');
        await tab.settle();
        check(await tab.eval(`document.querySelector('[data-panel="send"]').hidden`) === false, 'it opens on the send tab');
        check(await tab.eval(`document.getElementById('sendDrop').textContent.includes('10 GB') && document.querySelector('.tf-panels').dataset.maxBytes === String(10 * 1024 ** 3)`), 'the real size limit is shown');
        check(await tab.eval(`document.getElementById('btnSend').disabled`), 'nothing chosen and no message: nothing to send');
        await click(tab, '#tfTabs [data-tab="receive"]');
        await sleep(200);
        check(await tab.eval(`document.getElementById('btnReceive').disabled`), 'the receive button waits for six digits');
        await fill(tab, '#receiveCode', '12ab34');
        check(await tab.eval(`document.getElementById('receiveCode').value`) === '1234', 'only digits are accepted');
        await fill(tab, '#receiveCode', '000000');
        check(await tab.eval(`!document.getElementById('btnReceive').disabled`), 'six digits enable it');
        await click(tab, '#btnReceive');
        await sleep(900);
        check(await tab.eval(`!document.getElementById('receiveError').hidden`), 'an unknown code is explained in the form');
        await click(tab, '#tfTabs [data-tab="history"]');
        await sleep(700);
        check(await tab.eval(`document.getElementById('historyList').getAttribute('aria-busy')`) === null, 'the history loads');

        console.log('Files');
        await tab.goto(BASE + '/files');
        await tab.settle();
        check(await tab.eval(`document.querySelectorAll('#filesGrid .file-item').length`) >= 3, 'the folder lists its files and folders');
        check(await tab.eval(`document.querySelector('.file-item:first-child').dataset.fileType`) === 'folder', 'folders come first');
        check(await tab.eval(`[...document.querySelectorAll('.file-item')].every(i => i.querySelector('.file-name') && i.querySelector('.file-checkbox').getAttribute('aria-label'))`), 'every row has a name button and a labelled checkbox');
        await click(tab, '#btnCreateFolder');
        await sleep(300);
        await click(tab, '#nameForm [type="submit"]');
        await sleep(200);
        check(await tab.eval(`!document.getElementById('nameError').hidden`), 'an empty folder name shows an error in the form');
        await fill(tab, '#nameInput', `โฟลเดอร์ ${STAMP}`);
        await click(tab, '#nameForm [type="submit"]');
        await sleep(900);
        check(await tab.eval(`document.getElementById('filesGrid').textContent.includes(${JSON.stringify(STAMP)})`), 'a new folder is listed');
        const folderList = await api(tab, '/api/files');
        const made1 = (folderList.body.files || []).find(f => f.name.includes(STAMP));
        check(!!made1, 'it reached the server');
        if (made1) made.files.push(made1.id);
        await click(tab, `.file-item[data-file-id="${made1.id}"] .file-more`);
        await sleep(200);
        check(await tab.eval(`!document.getElementById('ctxMenu').hidden`), 'the more button opens the menu');
        check(await tab.eval(`document.activeElement.classList.contains('ctx-item')`), 'with the first item focused');
        await key(tab, 'Escape');
        await sleep(200);
        check(await tab.eval(`document.getElementById('ctxMenu').hidden`), 'Escape closes it');
        await click(tab, `.file-item[data-file-id="${made1.id}"] .file-checkbox`);
        check(await tab.eval(`!document.getElementById('batchToolbar').hidden`), 'ticking a row shows the selection bar');
        await click(tab, '#btnBatchClear');
        await click(tab, '#btnGridView');
        check(await tab.eval(`!document.getElementById('filesGrid').classList.contains('list-view')`), 'the tile view can be chosen');
        await click(tab, '#btnListView');

        console.log('Settings');
        await tab.viewport({ width: 1366, height: 900, mobile: false });
        await tab.eval(`localStorage.removeItem('settings_last_tab')`);
        await tab.goto(BASE + '/settings');
        await tab.settle();
        await sleep(300);
        check(await tab.eval(`document.querySelector('.settings-tab[aria-selected="true"]').dataset.tab`) === 'profile', 'it opens on the profile topic');
        check(await tab.eval(`document.querySelectorAll('.settings-pane:not([hidden])').length`) === 1, 'only one pane is shown');
        // ทุก pane มีแท็บของตัวเอง เทียบกันเอง ไม่ใช้ตัวเลขตายตัว เพิ่มหัวข้อแล้วไม่ต้องตามแก้
        check(await tab.eval(`document.querySelectorAll('.settings-tab').length === document.querySelectorAll('.settings-pane').length && document.querySelectorAll('.settings-tab').length >= 15`), 'every topic is listed');
        await click(tab, '.settings-tab[data-tab="categories"]');
        await sleep(600);
        check(await tab.eval(`document.getElementById('tab-categories').hidden`) === false, 'a topic opens its pane');
        check(await tab.eval(`document.querySelectorAll('#finCatListExpense .cat-item, #finCatListIncome .cat-item').length`) >= 1, 'and loads its list the first time');
        await tab.eval(`document.querySelector('.settings-tab[data-tab="categories"]').focus()`);
        await key(tab, 'ArrowDown');
        await sleep(300);
        check(await tab.eval(`document.querySelector('.settings-tab[aria-selected="true"]').dataset.tab`) === 'stock-api', 'the arrow keys move between topics');
        check(await tab.eval(`document.querySelectorAll('#stockKeysList .stock-key-row').length`) >= 1, 'the keys list loads when that topic opens');

        await click(tab, '.settings-tab[data-tab="password"]');
        await sleep(300);
        await fill(tab, '#pwNew', 'abcd1234XY!z');
        check(await tab.eval(`document.getElementById('pwStrength').dataset.level`) === 'good', 'a strong password reads as good');
        await fill(tab, '#pwConfirm', 'different');
        check(await tab.eval(`document.getElementById('pwMatchHint').classList.contains('bad')`), 'a mismatch is called out');
        check(await tab.eval(`getComputedStyle(document.getElementById('tfaOn')).display`) === 'none', 'the unused 2FA states are hidden');
        await fill(tab, '#pwNew', '');
        await fill(tab, '#pwConfirm', '');

        await click(tab, '.settings-tab[data-tab="menus"]');
        await sleep(300);
        check(await tab.eval(`document.querySelectorAll('.menu-group').length`) >= 5, 'menus are grouped by place');
        check(!(await tab.eval(`!!document.getElementById('mobileTab1')`)), 'the old bottom-bar choice is gone');
        // Hide every page in life: its index tab leaves with them.
        await tab.eval(`['habits', 'focus', 'skills', 'exercise', 'food-notes'].forEach(k => { const box = document.querySelector('input[name="visible_menus[]"][value="' + k + '"]'); if (box) box.checked = false; })`);
        await click(tab, '#btnSaveMenus');
        await sleep(2000);
        await tab.settle();
        check(!(await tab.eval(`!!document.querySelector('#appFlags [data-place="life"]')`)), 'a place with every page hidden loses its tab');
        check(await tab.eval(`document.querySelectorAll('#appFlags .flag').length`) === 4, 'the other tabs stay');
        // Put the choice back.
        const everyMenu = ['tasks', 'projects', 'planner', 'habits', 'focus', 'skills', 'exercise', 'food-notes', 'finance', 'subscriptions', 'stocks', 'notes', 'bookmarks', 'files', 'safe', 'transfer', 'file-tools', 'ai', 'calculator'];
        await api(tab, '/api/settings/menus', { method: 'POST', body: JSON.stringify({ menus: everyMenu, order: everyMenu }) });

        await click(tab, '.settings-tab[data-tab="app-shares"]');
        await sleep(600);
        await click(tab, '#btnCreateAppShare');
        await sleep(200);
        check(await tab.eval(`!document.getElementById('appShareError').hidden`), 'creating a menu share without a name shows an error in the page');
        await fill(tab, '#asNewLabel', `แชร์ ${STAMP}`);
        await tab.eval(`document.querySelector('input[name="as_menus[]"][value="tasks"]').click()`);
        await click(tab, '#btnCreateAppShare');
        await sleep(900);
        check(await tab.eval(`document.getElementById('appSharesTableBody').textContent.includes(${JSON.stringify(STAMP)})`), 'a new menu share is listed');
        const appShares = await api(tab, '/api/app-shares');
        const appShare = (appShares.body.shares || []).find(s => (s.label || '').includes(STAMP));
        check(!!appShare, 'it reached the server');
        if (appShare) made.appShares.push(appShare.id);

        console.log('Reminder defaults');
        await click(tab, '.settings-tab[data-tab="telegram"]');
        await sleep(400);
        check((await tab.eval(`document.querySelectorAll('.remind-default-event').length`)) === 4, 'the planner reminder default has four choices');
        check((await tab.eval(`document.querySelectorAll('.remind-default-sub').length`)) === 4, 'the charge reminder default has four choices');
        await tab.eval(`document.querySelectorAll('.remind-default-event').forEach(cb => { cb.checked = cb.value === '3'; })`);
        await click(tab, '#btnSaveReminderDefaults');
        await sleep(700);
        check(await tab.eval(`document.getElementById('toastContainer').textContent.includes('บันทึกค่าเริ่มแล้ว')`), 'saving the default says so');
        await tab.goto(BASE + '/planner');
        await tab.settle();
        await click(tab, '[data-act="openAddEvent"]');
        await sleep(300);
        check(await tab.eval(`[...document.querySelectorAll('.event-remind-day:checked')].map(c => c.value).join(',')`) === '3', 'a new event is ticked from the settings default');
        await tab.eval(`closeModal('eventModal')`);
        // An empty default means "no reminders", not the factory 0,1.
        await api(tab, '/api/settings/reminder-defaults', { method: 'POST', body: JSON.stringify({ event_remind_default: [], subscription_remind_default: [] }) });
        await tab.goto(BASE + '/planner');
        await tab.settle();
        await click(tab, '[data-act="openAddEvent"]');
        await sleep(300);
        check(await tab.eval(`document.querySelectorAll('.event-remind-day:checked').length`) === 0, 'an empty default ticks nothing');
        await tab.eval(`closeModal('eventModal')`);
        // Put the factory defaults back: the planner and charge steps above expect them on a rerun.
        await api(tab, '/api/settings/reminder-defaults', { method: 'POST', body: JSON.stringify({ event_remind_default: ['0', '1'], subscription_remind_default: ['1', '3'] }) });

        console.log('Projects');
        await tab.goto(BASE + '/projects');
        await tab.settle();
        await sleep(600);
        check(await tab.eval(`document.querySelectorAll('#projectsGrid .proj-row').length`) >= 1, 'the projects are listed');
        check(await tab.eval(`document.querySelector('.proj-row[aria-pressed="true"]') !== null`), 'the open one is marked');
        check(await tab.eval(`document.querySelectorAll('#kanbanBoard .kanban-column').length`) >= 1, 'the board draws its columns from the project');
        check(await tab.eval(`document.querySelector('#aiSummaryCardWrap').textContent.includes('ไม่ได้ใช้ AI')`), 'the summary says it is not AI');
        await fill(tab, '#projectSearch', 'ไม่มีทางเจอ' + STAMP);
        await sleep(300);
        check(await tab.eval(`document.querySelectorAll('#projectsGrid .proj-row').length`) === 0, 'a search that matches nothing empties the list');
        check(await tab.eval(`document.getElementById('projectsGrid').textContent.includes('ล้างตัวกรอง')`), 'and offers to clear the filter');
        await fill(tab, '#projectSearch', '');
        await sleep(300);

        // A project in two steps: pick the type, then name it.
        await click(tab, '[data-act="openCreateProjectModal"]');
        await sleep(300);
        check(await tab.eval(`document.getElementById('createProjectStep1').hidden === false && document.getElementById('createProjectStep2').hidden`), 'the create dialog starts on step 1');
        check(await tab.eval(`document.querySelectorAll('#createProjectStep1 input[name="ptype"]').length`) === 4, 'four type cards are offered');
        check(await tab.eval(`document.querySelector('#createProjectStep1 input[name="ptype"]:checked')?.value`) === 'general', 'general is picked to begin with');
        await click(tab, '#createProjectNext');
        await sleep(200);
        check(await tab.eval(`document.getElementById('createProjectStep2').hidden === false`), 'next opens step 2');
        await click(tab, '#createProjectSubmit');
        await sleep(200);
        check(await tab.eval(`!document.getElementById('newProjError').hidden`), 'a project without a name shows an error in the form');
        await fill(tab, '#newProjName', `โปรเจค ${STAMP}`);
        await click(tab, '#createProjectSubmit');
        await sleep(1500);
        check(await tab.eval(`document.getElementById('activeProjectTitle').textContent.includes(${JSON.stringify(STAMP)})`), 'a new project opens its board');
        check(await tab.eval(`document.querySelectorAll('#kanbanBoard .kanban-column').length`) === 4, 'a general project gets its four columns');
        const projectList = await api(tab, '/api/projects');
        const newProject = (projectList.body.projects || []).find(p => p.name.includes(STAMP));
        check(!!newProject, 'it reached the server');
        if (newProject) made.projects.push(newProject.id);

        // ?project=<id> opens that board, not the first project in the list (the Today page's ↗ links here).
        const second = await api(tab, '/api/projects', { method: 'POST', body: JSON.stringify({ name: `อีกโปรเจค ${STAMP}` }) });
        if (second.body?.id) made.projects.push(second.body.id);
        // The older project first: the list is newest-first, so only that one would fall back to the wrong board.
        for (const [id, name] of [[newProject?.id, `โปรเจค ${STAMP}`], [second.body?.id, `อีกโปรเจค ${STAMP}`]]) {
            await tab.goto(`${BASE}/projects?project=${id}`);
            await sleep(1500);
            check(await tab.eval(`document.getElementById('activeProjectTitle').textContent.trim()`) === name, `?project= opens "${name}"`);
        }
        check(await tab.eval(`location.search`) === `?project=${second.body?.id}`, 'the URL keeps ?project= while that project is open');
        // Opening another project drops the stale ?project=, so a reload stays on the one in view.
        await click(tab, `.proj-row[data-args="[${newProject?.id}]"]`);
        await sleep(1500);
        check(await tab.eval(`location.search`) === '', 'opening another project clears ?project= from the URL', await tab.eval(`location.href`));
        // Back on the newer project, where the steps below expect to start.
        await tab.goto(`${BASE}/projects?project=${second.body?.id}`);
        await sleep(1500);

        const firstColumnId = await tab.eval(`document.querySelector('#kanbanBoard .kanban-column')?.dataset.columnId`);
        check(!!firstColumnId, 'each board column carries its id');
        await click(tab, `[data-act="toggleQuickAddForm"][data-args="[${firstColumnId}]"]`);
        await sleep(200);
        check(await tab.eval(`document.activeElement.id`) === `quickadd-col-${firstColumnId}-input`, 'adding a task puts the cursor in its field');
        await fill(tab, `#quickadd-col-${firstColumnId}-input`, `งาน ${STAMP}`);
        await key(tab, 'Enter');
        await sleep(2500); // รอ insert+render บน DB ที่โตขึ้น เหมือนขั้น inbox
        check(await tab.eval(`document.getElementById('col-${firstColumnId}-list').textContent.includes(${JSON.stringify(STAMP)})`), 'the task lands in the column');
        check(await tab.eval(`document.getElementById('col-${firstColumnId}-count').textContent`) === '1', 'and the column counts it');

        await click(tab, `#col-${firstColumnId}-list [data-act="openEditTask"]`);
        await sleep(300);
        const secondColumnId = await tab.eval(`document.querySelectorAll('#kanbanBoard .kanban-column')[1]?.dataset.columnId`);
        await fill(tab, '#editTaskColumn', secondColumnId);
        await fill(tab, '#editTaskPriority', 'Critical');
        await click(tab, '[data-act="addChecklistItem"]');
        await fill(tab, '#newChecklistItemInput', 'ขั้นแรก');
        await click(tab, '[data-act="addChecklistItem"]');
        await sleep(900);
        check(await tab.eval(`document.querySelectorAll('#modalChecklistList .checklist-item').length`) === 1, 'a checklist item can be added in the dialog');
        await click(tab, '#editTaskForm [type="submit"]');
        await sleep(1500);
        check(await tab.eval(`document.getElementById('col-${secondColumnId}-list').textContent.includes(${JSON.stringify(STAMP)})`), 'changing the column in the dialog moves the card');
        check(await tab.eval(`document.querySelector('#col-${secondColumnId}-list .kanban-card').dataset.priority`) === 'critical', 'and its priority shows');
        check(await tab.eval(`document.querySelector('#col-${secondColumnId}-list .kcard-check').textContent.includes('0/1')`), 'with its checklist count');

        // ---------- the list, the calendar and the filter they share with the board ----------
        console.log('Project views');
        const today = await tab.eval(`serverToday()`);
        await api(tab, `/api/projects/${second.body.id}/tasks`, { method: 'POST', body: JSON.stringify({ title: `มีวันส่ง ${STAMP}`, column_id: Number(firstColumnId), priority: 'Low', due_date: today }) });
        await tab.eval(`selectProject(${second.body.id})`);
        await sleep(1200);
        const visibleRows = () => tab.eval(`document.querySelectorAll('#taskListBody tr.row').length`);

        await click(tab, '#tabList');
        await sleep(200);
        check(await tab.eval(`!document.getElementById('listPanel').hidden && document.getElementById('boardPanel').hidden`), 'the list tab replaces the board');
        check(await visibleRows() === 2, 'the list shows every task of the project', String(await visibleRows()));
        check(await tab.eval(`document.querySelectorAll('#taskListBody tr.grp-row').length`) === 2, 'grouped by column by default');
        check(await tab.eval(`document.querySelector('#taskListBody tr.row .task-open').textContent.startsWith('มีวันส่ง')`), 'sorted by due date, dated tasks first');
        // Sorting works inside each group, so compare across columns without groups.
        await fill(tab, '#taskListGroup', '');
        check(await tab.eval(`document.querySelectorAll('#taskListBody tr.grp-row').length`) === 0, 'the list can drop its groups');
        await click(tab, '#taskListTable [data-sort="priority"] .th-sort');
        check(await tab.eval(`document.querySelector('#taskListTable [data-sort="priority"]').getAttribute('aria-sort')`) === 'ascending', 'a header sorts and says so');
        check(await tab.eval(`document.querySelector('#taskListBody tr.row .task-open').textContent.startsWith('งาน ')`), 'critical before low');

        await fill(tab, '#taskFilterDue', 'none');
        await sleep(100);
        check(await visibleRows() === 1, 'the due filter narrows the list');
        check(await tab.eval(`!document.getElementById('taskFilterState').hidden && document.getElementById('taskFilterState').textContent.includes('1 จาก 2')`), 'and says how much it hides');

        await click(tab, '#tabCalendar');
        await sleep(100);
        check(await tab.eval(`document.getElementById('taskFilterDue').value`) === 'none', 'the filter stays when the tab changes');
        check(await tab.eval(`document.getElementById('taskCalUnscheduled').textContent.includes('ยังไม่ลงวัน (1)')`), 'the calendar keeps undated tasks aside');
        check(await tab.eval(`!document.querySelector('#taskCalGrid .cal-chip')`), 'and the filter hides the dated one from the month');
        await click(tab, '#tabBoard');
        await sleep(100);
        check(await tab.eval(`document.querySelectorAll('#kanbanBoard .kanban-card').length`) === 1, 'the board obeys the same filter');
        check(await tab.eval(`!document.getElementById('boardFilterNote').hidden`), 'and says why its cards cannot be dragged');

        await tab.goto(`${BASE}/projects?project=${second.body.id}`);
        await sleep(1500);
        check(await tab.eval(`document.getElementById('taskFilterDue').value`) === 'none', 'the filter survives a reload');
        await click(tab, '#taskFilterClear');
        await click(tab, '#tabCalendar');
        await sleep(100);
        check(await tab.eval(`document.querySelector('#taskCalGrid .cal-cell.today .cal-chip')?.textContent.startsWith('มีวันส่ง')`), 'clearing the filter puts the dated task on today');
        await click(tab, '#taskCalGrid .cal-cell.today .cal-chip');
        await sleep(400);
        check(await tab.eval(`new URL(location.href).searchParams.get('task')`) !== null, 'a calendar task opens its details');
        await tab.eval(`document.querySelector('#editTaskModal [data-close-modal]')?.click()`);
        await sleep(200);

        await click(tab, '#tabOverview');
        await sleep(100);
        check(await tab.eval(`document.getElementById('taskFilters').hidden`), 'the overview tab has no task filter');
        check(await tab.eval(`!!document.querySelector('#overviewPanel #analyticsWidgetCard') && !!document.querySelector('#overviewPanel #chatWidgetCard')`), 'the figures and the chat moved into the overview tab');

        await fill(tab, '#chatMessageInput', `สวัสดีทีม ${STAMP}`);
        await tab.eval(`document.getElementById('chatMessageInput').focus()`);
        await key(tab, 'Enter');
        await sleep(1200);
        check(await tab.eval(`document.getElementById('chatMessagesList').textContent.includes(${JSON.stringify(STAMP)})`), 'a chat message appears after sending');

        // ---------- custom fields: set up in settings, filled in the panel, shown and filtered in the list ----------
        console.log('Project fields');
        await click(tab, '#tabSettings');
        await click(tab, '#settingsNavFields');
        await sleep(100);
        check(await tab.eval(`!document.getElementById('settingsFields').hidden`), 'the settings have a fields section');
        await fill(tab, '#fieldName', 'แพลตฟอร์ม');
        await fill(tab, '#fieldKind', 'select');
        check(await tab.eval(`!document.getElementById('fieldOptionsGroup').hidden`), 'a select field asks for its options');
        await fill(tab, '#fieldOptions', 'iOS\nเว็บ');
        await click(tab, '#fieldAddSubmit');
        await sleep(1500);
        check(await tab.eval(`[...document.querySelectorAll('#fieldLines .field-line input')].some(i => i.value === 'แพลตฟอร์ม')`), 'the new field is listed');
        await fill(tab, '#fieldName', 'ชั่วโมง');
        await fill(tab, '#fieldKind', 'number');
        await click(tab, '#fieldAddSubmit');
        await sleep(1500);
        check(await tab.eval(`document.querySelectorAll('#fieldLines .field-line').length`) === 2, 'a second field is added');

        await tab.eval(`openEditTask(activeProjectData.tasks.find(t => t.title === ${JSON.stringify('งาน ' + STAMP)}).id)`);
        await sleep(400);
        check(await tab.eval(`document.querySelectorAll('#editTaskCustom [data-field-id]').length`) === 2, 'the task panel shows both fields');
        await tab.eval(`(() => { const [platform, hours] = document.querySelectorAll('#editTaskCustom [data-field-id]'); platform.value = 'เว็บ'; hours.value = '6'; })()`);
        await click(tab, '#editTaskForm [type="submit"]');
        await sleep(1500);
        await click(tab, '#tabList');
        await sleep(100);
        check(await tab.eval(`[...document.querySelectorAll('#taskListTable thead th.c-field')].map(th => th.textContent).join(',')`) === 'แพลตฟอร์ม,ชั่วโมง', 'the list gets a column per field');
        check(await tab.eval(`[...document.querySelectorAll('#taskListBody tr.row')].some(r => r.textContent.includes('เว็บ') && r.textContent.includes('6'))`), 'showing the values filled in the panel');
        await fill(tab, '#taskFieldFilters select', 'iOS');
        check(await visibleRows() === 0, 'a field filter narrows the list');
        await fill(tab, '#taskFieldFilters select', 'เว็บ');
        check(await visibleRows() === 1, 'to the tasks with that value');
        await click(tab, '#taskFilterClear');

        await click(tab, '#tabSettings');
        await click(tab, '#settingsNavFields');
        await click(tab, '#fieldLines [data-act="deleteField"]');
        await sleep(200);
        check(await tab.eval(`document.querySelector('.df-dialog[open]')?.textContent.includes('1 งาน')`), 'deleting a field says how many tasks lose a value');
        await click(tab, '.df-dialog[open] button[type="submit"]');
        await sleep(1500);
        check(await tab.eval(`document.querySelectorAll('#fieldLines .field-line').length`) === 1, 'the field is gone');
        await tab.eval(`showSettingsSection('team'); showProjectTab('board')`);

        // ---------- the settings tab: team, columns and type ----------
        console.log('Project settings');
        await click(tab, '#tabSettings');
        await sleep(300);
        check(await tab.eval(`document.getElementById('tabSettings').getAttribute('aria-selected')`) === 'true', 'the settings tab opens');
        check(await tab.eval(`document.getElementById('settingsPanel').hidden === false && document.getElementById('boardPanel').hidden`), 'and the board makes room for it');
        check(await tab.eval(`document.getElementById('settingsNavTeam').getAttribute('aria-current')`) === 'page', 'team and permissions is the first section');
        check(await tab.eval(`document.getElementById('teamSoloEmpty').hidden === false`), 'a fresh project says the owner is alone');
        check(await tab.eval(`document.getElementById('teamSoloEmpty').textContent.includes('ตอนนี้มีคุณคนเดียว')`), 'and invites the first teammate');
        check(await tab.eval(`document.querySelector('.perm th.mine')?.dataset.roleCol`) === 'owner', 'the permission table underlines the caller\'s role');

        // Invite an existing test account, change its role, then remove it again.
        const beforeMembers = await api(tab, `/api/projects/${second.body.id}/members`);
        const leftover = (beforeMembers.body.members || []).find(m => m.username === 'shots_empty');
        if (leftover) await api(tab, `/api/projects/${second.body.id}/members/${leftover.id}`, { method: 'DELETE' });
        await fill(tab, '#inviteSearchInput', 'shots_empty');
        await fill(tab, '#inviteRoleSelect', 'Editor');
        await click(tab, '#inviteMemberForm [type="submit"]');
        await sleep(1500);
        check(await tab.eval(`[...document.querySelectorAll('#projectMembersList .member')].some(m => m.textContent.includes('ผู้ใช้ใหม่'))`), 'the invited member appears in the team');
        await tab.eval(`(() => {
            const row = [...document.querySelectorAll('#projectMembersList .member')].find(m => m.textContent.includes('ผู้ใช้ใหม่'));
            const select = row?.querySelector('select');
            if (!select) return false;
            select.value = 'Viewer';
            select.dispatchEvent(new Event('change', { bubbles: true }));
            return true;
        })()`);
        await sleep(1500);
        check(await tab.eval(`(() => {
            const row = [...document.querySelectorAll('#projectMembersList .member')].find(m => m.textContent.includes('ผู้ใช้ใหม่'));
            return row?.querySelector('select')?.value;
        })()`) === 'Viewer', 'the role changes to viewer');
        await tab.eval(`(() => {
            const row = [...document.querySelectorAll('#projectMembersList .member')].find(m => m.textContent.includes('ผู้ใช้ใหม่'));
            const button = row && [...row.querySelectorAll('button')].find(b => b.textContent.trim() === 'เอาออก');
            if (!button) return false;
            button.click();
            return true;
        })()`);
        await sleep(300);
        check(await tab.eval(`document.querySelector('.df-dialog[open]')?.textContent.includes('ผู้ใช้ใหม่')`), 'removing a member asks first');
        await click(tab, '.df-dialog[open] button[type="submit"]');
        await sleep(1500);
        check(await tab.eval(`![...document.querySelectorAll('#projectMembersList .member')].some(m => m.textContent.includes('ผู้ใช้ใหม่'))`), 'the removed member is gone');

        // Columns, variant A: add, rename, then delete a column that holds a task.
        await click(tab, '#settingsNavColumns');
        await sleep(300);
        check(await tab.eval(`document.getElementById('columnsDenied').hidden`), 'an owner may edit the columns');
        await click(tab, '#colAddButton-doing');
        await sleep(200);
        await fill(tab, '#colAddInput-doing', 'รอรีวิวโค้ด');
        await click(tab, '#colAdd-doing .btn-primary');
        await sleep(1500);
        check(await tab.eval(`[...document.querySelectorAll('#colLines-doing input')].some(i => i.value === 'รอรีวิวโค้ด')`), 'a column is added to "กำลังทำ"');
        await tab.eval(`(() => {
            const input = [...document.querySelectorAll('#colLines-doing input')].find(i => i.value === 'รอรีวิวโค้ด');
            if (!input) return false;
            input.value = 'รอรีวิวโค้ด v2';
            input.dispatchEvent(new Event('change', { bubbles: true }));
            return true;
        })()`);
        await sleep(1500);
        await click(tab, '#tabBoard');
        await sleep(200);
        check(await tab.eval(`[...document.querySelectorAll('#kanbanBoard .kanban-column-title')].some(h => h.textContent.trim() === 'รอรีวิวโค้ด v2')`), 'the board shows the new column name');
        await click(tab, '#tabSettings');
        await click(tab, '#settingsNavColumns');
        await sleep(300);

        await tab.eval(`(() => {
            const row = [...document.querySelectorAll('#colLines-doing .col-line')].find(r => r.querySelector('input')?.value === 'กำลังทำ');
            const button = row?.querySelector('button');
            if (!button) return false;
            button.click();
            return true;
        })()`);
        await sleep(300);
        check(await tab.eval(`document.getElementById('deleteColumnModal').classList.contains('active')`), 'deleting a column with tasks opens the move dialog');
        check(await tab.eval(`document.getElementById('deleteColumnTitle').textContent.includes('กำลังทำ')`), 'the dialog names the column');
        const doneColumnId = await tab.eval(`(() => {
            const row = [...document.querySelectorAll('#columnsEditor .col-line')].find(r => r.querySelector('input')?.value === 'เสร็จแล้ว');
            return row ? row.dataset.columnId : null;
        })()`);
        await fill(tab, '#deleteColumnMoveTo', doneColumnId);
        await click(tab, '#deleteColumnForm [type="submit"]');
        await sleep(1800);
        check(await tab.eval(`document.getElementById('col-' + ${JSON.stringify(doneColumnId)} + '-list').textContent.includes(${JSON.stringify('งาน ' + STAMP)})`), 'the task moved to the chosen column');
        check(await tab.eval(`[...document.querySelectorAll('#kanbanBoard .kanban-column-title')].every(h => h.textContent.trim() !== 'กำลังทำ')`), 'the deleted column left the board');
        check(await tab.eval(`(() => {
            const row = [...document.querySelectorAll('#columnsEditor .col-line')].find(r => r.querySelector('input')?.value === 'เสร็จแล้ว');
            return !!row && !!row.querySelector('button[disabled]');
        })()`), 'the only column of "เสร็จ" cannot be deleted');
        check(await tab.eval(`document.getElementById('colLines-done').textContent.includes('คอลัมน์เดียวของกลุ่ม "เสร็จ" ต้องมีไว้ ลบไม่ได้')`), 'and says why');

        // Type: the owner changes it and the coloured ear follows.
        await click(tab, '#settingsNavType');
        await sleep(300);
        check(await tab.eval(`document.getElementById('typeChangeOwner').hidden === false`), 'the owner sees the type buttons');
        await click(tab, '[data-type-button="marketing"]');
        await sleep(300);
        check(await tab.eval(`document.querySelector('.df-dialog[open]')?.textContent.includes('คอลัมน์ งาน ทีม และแชทไม่เปลี่ยน')`), 'changing type explains what is hidden');
        await click(tab, '.df-dialog[open] button[type="submit"]');
        await sleep(1800);
        check(await tab.eval(`document.getElementById('activeProjectEar').textContent`) === 'การตลาด', 'the project ear names the new type');
        check(await tab.eval(`document.getElementById('typeCurrentEar').textContent`) === 'การตลาด', 'and the type panel agrees');

        // A software project through the same two steps: its five columns come from its type.
        console.log('Project type');
        await tab.goto(BASE + '/projects');
        await tab.settle();
        await sleep(600);
        await click(tab, '[data-act="openCreateProjectModal"]');
        await sleep(300);
        await tab.eval(`document.querySelector('#createProjectStep1 input[name="ptype"][value="software"]').click()`);
        check(await tab.eval(`document.querySelector('#createProjectStep1 input[name="ptype"]:checked').value`) === 'software', 'the software card can be picked');
        await click(tab, '#createProjectNext');
        await sleep(200);
        check(await tab.eval(`document.getElementById('createStepTypeName').textContent`) === 'พัฒนาซอฟต์แวร์', 'step 2 names the chosen type');
        const softwareName = `ซอฟต์แวร์ ${STAMP}`;
        await fill(tab, '#newProjName', softwareName);
        await click(tab, '#createProjectSubmit');
        await sleep(1800);
        check(await tab.eval(`document.getElementById('activeProjectTitle').textContent`) === softwareName, 'the software project opens its board');
        const softwareColumns = await tab.eval(`[...document.querySelectorAll('#kanbanBoard .kanban-column-title')].map(h => h.textContent.trim())`);
        check(JSON.stringify(softwareColumns) === JSON.stringify(['ต้องทำ', 'กำลังทำ', 'รอรีวิว', 'ทดสอบ', 'เสร็จ']), 'it gets the five software columns', JSON.stringify(softwareColumns));
        const softwareList = await api(tab, '/api/projects');
        const softwareProject = (softwareList.body.projects || []).find(p => p.name === softwareName);
        check(!!softwareProject, 'the software project reached the server');
        if (softwareProject) made.projects.push(softwareProject.id);

        // โปรเจคซอฟต์แวร์ใหม่เปิดใช้รอบงานไว้โดยปริยาย ปิดไว้ก่อนเพื่อตรวจหน้าจอเดิม
        // แล้วค่อยเปิดใหม่ในส่วน "Sprints" ด้านล่าง
        const offSprints = await api(tab, `/api/projects/${softwareProject.id}`, { method: 'PUT', body: JSON.stringify({ use_sprints: 0 }) });
        check(offSprints.status === 200, 'sprint mode can be turned off for the existing checks', JSON.stringify(offSprints.body));
        await tab.goto(`${BASE}/projects?project=${softwareProject.id}`);
        await sleep(1500);

        const testingColumnId = await tab.eval(`document.querySelector('#kanbanBoard .kanban-column:nth-child(4)')?.dataset.columnId`);
        await click(tab, `[data-act="toggleQuickAddForm"][data-args="[${testingColumnId}]"]`);
        await sleep(200);
        await fill(tab, `#quickadd-col-${testingColumnId}-input`, `ทดสอบระบบ ${STAMP}`);
        await key(tab, 'Enter');
        await sleep(1500);
        await tab.goto(`${BASE}/projects?project=${softwareProject?.id}`);
        await sleep(1500);
        check(await tab.eval(`document.getElementById('col-${testingColumnId}-list').textContent.includes(${JSON.stringify('ทดสอบระบบ ' + STAMP)})`), 'a quick-added task is still in "ทดสอบ" after a reload');
        check(await tab.eval(`document.querySelector('.proj-row[data-args="[${softwareProject?.id}]"]')?.textContent.includes('พัฒนาซอฟต์แวร์')`), 'the project row names its type');

        // งานชนิดซอฟต์แวร์: งานใหญ่/เรื่องผู้ใช้/งานย่อย เลขงาน และตัวกรองเลขงาน
        console.log('Software tasks');
        const softwareTaskList = await api(tab, `/api/projects/${softwareProject.id}/tasks`);
        const softwarePrefix = softwareTaskList.body?.project?.key_prefix || '';
        const epicRes = await api(tab, `/api/projects/${softwareProject.id}/tasks`, { method: 'POST', body: JSON.stringify({ title: `งานใหญ่ ${STAMP}`, kind: 'epic' }) });
        check(epicRes.status === 201, 'an epic can be created', JSON.stringify(epicRes.body));
        const epicId = epicRes.body.id;
        const storyRes = await api(tab, `/api/projects/${softwareProject.id}/tasks`, {
            method: 'POST',
            body: JSON.stringify({ title: `เรื่องผู้ใช้ ${STAMP}`, kind: 'story', parent_id: epicId, story_points: 5, column_id: Number(testingColumnId) })
        });
        check(storyRes.status === 201, 'a story with five points sits under the epic', JSON.stringify(storyRes.body));
        const storyId = storyRes.body.id;
        const storyNumber = storyRes.body.number;
        const storyKey = `${softwarePrefix}-${storyNumber}`;
        const subRes = await api(tab, `/api/projects/${softwareProject.id}/tasks`, {
            method: 'POST',
            body: JSON.stringify({ title: `งานย่อย ${STAMP}`, kind: 'sub', parent_id: storyId, column_id: Number(testingColumnId) })
        });
        check(subRes.status === 201, 'a sub-task sits under the story', JSON.stringify(subRes.body));
        const subId = subRes.body.id;

        await tab.goto(`${BASE}/projects?project=${softwareProject.id}`);
        await sleep(1500);
        check(await tab.eval(`document.querySelector('.kanban-card[data-id="${storyId}"]')?.textContent.includes(${JSON.stringify(storyKey)})`), 'a card shows the story key');
        check(await tab.eval(`(() => { const card = document.querySelector('.kanban-card[data-id="${subId}"]'); return !!card && card.classList.contains('is-sub') && card.textContent.includes(${JSON.stringify('↳ ' + storyKey)}); })()`), 'the sub card is dashed and names its parent key');
        check(await tab.eval(`!document.querySelector('.kanban-card[data-id="${epicId}"]')`), 'the epic has no board card');

        await fill(tab, '#taskFilterQ', storyKey);
        await sleep(500);
        check(await tab.eval(`document.querySelectorAll('#kanbanBoard .kanban-card').length`) === 1, 'searching the story key leaves exactly one card');
        await fill(tab, '#taskFilterQ', '');
        await sleep(300);

        await tab.eval(`openEditTask(${storyId})`);
        await sleep(500);
        check(await tab.eval(`document.getElementById('taskSubtasksSection').hidden === false && document.getElementById('taskSubtasksSection').textContent.includes('งานย่อย 0/1')`), 'the story panel counts its one sub-task');
        await key(tab, 'Escape');
        await sleep(300);

        await click(tab, '#tabSettings');
        await sleep(300);
        await click(tab, '#settingsNavSoftware');
        await sleep(300);
        await fill(tab, '#softwareKeyPrefix', 'QA');
        await click(tab, '#softwarePrefixSave');
        await sleep(2000);
        check(await tab.eval(`document.querySelector('.kanban-card[data-id="${storyId}"] .key')?.textContent`) === `QA-${storyNumber}`, 'changing the key prefix changes the story card key');

        // สลับชุดแต้มแล้วบันทึกเฉพาะชื่อ: แต้มเดิม 13 ต้องไม่ถูกส่งซ้ำจน 422
        console.log('Software scale change');
        const thirteen = await api(tab, `/api/projects/tasks/${storyId}`, { method: 'PUT', body: JSON.stringify({ story_points: 13 }) });
        check(thirteen.status === 200, 'the story can take 13 points on the fib scale', JSON.stringify(thirteen.body));
        const tenScale = await api(tab, `/api/projects/${softwareProject.id}`, { method: 'PUT', body: JSON.stringify({ point_scale: 'ten' }) });
        check(tenScale.status === 200, 'the project can switch to the ten scale', JSON.stringify(tenScale.body));
        await tab.goto(`${BASE}/projects?project=${softwareProject.id}`);
        await sleep(1500);
        await tab.eval(`openEditTask(${storyId})`);
        await sleep(400);
        const changedTitle = `ชื่อใหม่ ${STAMP}`;
        await fill(tab, '#editTaskTitle', changedTitle);
        await click(tab, '#editTaskForm button[type="submit"]');
        await sleep(1800);
        const afterTitle = await api(tab, `/api/projects/${softwareProject.id}/tasks`);
        const savedStory = (afterTitle.body.tasks || []).find(task => Number(task.id) === Number(storyId));
        check(savedStory?.title === changedTitle, 'changing only the title saves after the scale changed', JSON.stringify(savedStory && savedStory.title));
        check(await tab.eval(`document.getElementById('taskError').hidden && !document.getElementById('taskError').textContent.trim()`), 'the panel reports no error after saving');

        // ตัวกรองงานใหญ่ต้องเห็นทั้งเรื่องผู้ใช้และงานย่อยของเรื่องนั้น
        await fill(tab, '#taskFilterEpic', String(epicId));
        await sleep(400);
        check(await tab.eval(`!!document.querySelector('.kanban-card[data-id="${storyId}"]')`), 'the epic filter keeps the story card');
        check(await tab.eval(`!!document.querySelector('.kanban-card[data-id="${subId}"]')`), 'the epic filter keeps the sub card under that story');
        await fill(tab, '#taskFilterEpic', '');
        await sleep(300);

        // ---------- sprints and the backlog ----------
        console.log('Sprints');
        await click(tab, '#tabSettings');
        await sleep(200);
        await click(tab, '#settingsNavSoftware');
        await sleep(200);
        check(await tab.eval(`document.getElementById('useSprintsToggle').checked === false`), 'sprint mode starts off for the checks above');
        check(await tab.eval(`document.getElementById('useSprintsToggle').disabled === false`), 'its switch is editable for the owner');
        await tab.eval(`document.getElementById('useSprintsToggle').click()`);
        await sleep(1800);
        check(await tab.eval(`document.getElementById('tabBacklog').hidden === false`), 'turning sprint mode on shows the backlog tab');
        await click(tab, '#tabBacklog');
        await sleep(300);
        check(await tab.eval(`document.getElementById('backlogPanel').hidden === false`), 'the backlog tab opens its panel');

        await click(tab, '#btnAddSprint');
        await sleep(1800);
        check(await tab.eval(`[...document.querySelectorAll('#backlogBlocks .bl-block')].some(block => block.textContent.includes('รอบ 1') && block.dataset.state === 'planned')`), 'a planned sprint named รอบ 1 appears');
        await click(tab, '#backlogBlocks [data-act="cancelSprintEdit"]');
        await sleep(200);

        const sprintList = await api(tab, `/api/projects/${softwareProject.id}/tasks`);
        const sprint = (sprintList.body.sprints || []).find(item => item.name === 'รอบ 1' && item.state === 'planned');
        check(!!sprint, 'the sprint reached the server');
        const sprintTaskA = await api(tab, `/api/projects/${softwareProject.id}/tasks`, { method: 'POST', body: JSON.stringify({ title: `งานรอบ A ${STAMP}`, kind: 'task', column_id: Number(testingColumnId), story_points: 3 }) });
        const sprintTaskB = await api(tab, `/api/projects/${softwareProject.id}/tasks`, { method: 'POST', body: JSON.stringify({ title: `งานรอบ B ${STAMP}`, kind: 'task', column_id: Number(testingColumnId), story_points: 2 }) });
        check(sprintTaskA.status === 201 && sprintTaskB.status === 201, 'two tasks were made for the sprint');
        const planned = await api(tab, `/api/projects/${softwareProject.id}/plan`, { method: 'POST', body: JSON.stringify({ sprint_id: Number(sprint.id), ids: [sprintTaskA.body.id, sprintTaskB.body.id] }) });
        check(planned.status === 200, 'two tasks were planned into the sprint', JSON.stringify(planned.body));
        await tab.eval(`selectProject(${softwareProject.id})`);
        await sleep(1500);
        await click(tab, '#tabBacklog');
        await sleep(300);
        check(await tab.eval(`document.querySelectorAll('#backlogBlocks .bl-block[data-sprint-id="${sprint.id}"] .bl-row').length === 2`), 'the planned sprint block lists both tasks');

        await click(tab, `#backlogBlocks [data-act="startSprint"][data-args="[${sprint.id}]"]`);
        await sleep(300);
        check(await tab.eval(`document.querySelector('.df-dialog[open]')?.textContent.includes('เริ่มรอบ')`), 'starting a sprint asks first');
        await click(tab, '.df-dialog[open] button[type="submit"]');
        await sleep(1800);
        await click(tab, '#tabBoard');
        await sleep(300);
        check(await tab.eval(`document.getElementById('boardSprintBar').textContent.includes('รอบ 1')`), 'the board bar names the active sprint');
        check(await tab.eval(`document.querySelectorAll('#kanbanBoard .kanban-card').length === 2`), 'the board shows only the two tasks of the sprint', String(await tab.eval(`document.querySelectorAll('#kanbanBoard .kanban-card').length`)));

        const sprintDoneColumnId = (await api(tab, `/api/projects/${softwareProject.id}/tasks`)).body.columns.find(column => column.grp === 'done').id;
        await api(tab, `/api/projects/tasks/${sprintTaskB.body.id}`, { method: 'PUT', body: JSON.stringify({ column_id: Number(sprintDoneColumnId) }) });
        await tab.eval(`selectProject(${softwareProject.id})`);
        await sleep(1500);

        // กราฟในแท็บภาพรวม: burndown ของรอบที่กำลังทำ
        await click(tab, '#tabOverview');
        await sleep(1500);
        check(await tab.eval(`document.getElementById('sprintReports').hidden === false`), 'the overview shows the sprint reports');
        check(await tab.eval(`!!document.querySelector('#burndownChart .actual')`), 'the burndown draws the actual line');
        check(await tab.eval(`!!document.querySelector('#burndownChart .dot')`), 'the burndown marks each returned day');
        const reportNow = await api(tab, `/api/projects/${softwareProject.id}/reports`);
        const burndownRemaining = reportNow.body.burndown?.days?.at(-1)?.remaining;
        const lastRemainingCell = await tab.eval(`document.querySelector('#burndownTable tbody tr:last-child td:nth-child(2)')?.textContent.trim()`);
        check(Number(lastRemainingCell) === Number(burndownRemaining), 'the burndown table ends at the sprint\'s not-done points', `${lastRemainingCell} vs ${burndownRemaining}`);
        await tab.viewport({ width: 375, height: 800, mobile: true });
        await sleep(200);
        check(await tab.eval(`document.documentElement.scrollWidth <= window.innerWidth`), 'at 375px the overview does not scroll sideways');
        await tab.viewport({ width: 1366, height: 900, mobile: false });
        await click(tab, '#tabBoard');
        await sleep(300);

        await click(tab, '[data-act="openCloseSprint"]');
        await sleep(300);
        check(await tab.eval(`document.getElementById('closeSprintModal').classList.contains('active')`), 'the sprint bar opens the close dialog');
        await tab.eval(`document.querySelector('#closeSprintModal input[name="closeCarry"][value="backlog"]').click()`);
        await click(tab, '#closeSprintForm [type="submit"]');
        await sleep(2200);
        check(await tab.eval(`document.getElementById('backlogPanel').hidden === false`), 'closing the sprint goes to the backlog');
        check(await tab.eval(`document.querySelector('#backlogBlocks .bl-block[data-sprint-id=""]')?.textContent.includes(${JSON.stringify(`งานรอบ A ${STAMP}`)})`), 'the unfinished task is back in the backlog block');

        await click(tab, '#tabBoard');
        await sleep(300);
        check(await tab.eval(`document.getElementById('boardSprintEmpty').hidden === false && document.getElementById('boardSprintEmpty').textContent.includes('ยังไม่มีรอบที่กำลังทำ')`), 'with no active sprint the board shows the empty state');

        // หลังปิดรอบแรก: velocity มีแท่งคู่หนึ่งแท่งและตารางตรงกับยอดของรอบนั้น
        await click(tab, '#tabOverview');
        await sleep(1500);
        check(await tab.eval(`document.querySelectorAll('#velocityChart .bar-plan').length === 1`), 'the velocity card shows one planned bar');
        check(await tab.eval(`document.querySelectorAll('#velocityChart .bar-done').length === 1`), 'and one completed bar');
        const velocityNow = await api(tab, `/api/projects/${softwareProject.id}/reports`);
        const closedSprint = velocityNow.body.velocity?.sprints?.[0];
        const velocityCells = await tab.eval(`[...document.querySelectorAll('#velocityTable tbody tr:last-child td')].map(cell => cell.textContent.trim())`);
        check(Array.isArray(velocityCells) && Number(velocityCells[1]) === Number(closedSprint?.committed) && Number(velocityCells[2]) === Number(closedSprint?.completed), 'the velocity table holds the closed sprint\'s planned and completed points', JSON.stringify(velocityCells));

        await tab.viewport({ width: 375, height: 800, mobile: true });
        await click(tab, '#tabBacklog');
        await sleep(300);
        check(await tab.eval(`document.documentElement.scrollWidth <= window.innerWidth`), 'at 375px the backlog does not scroll sideways');
        check(await tab.eval(`document.getElementById('backlogPanel').scrollWidth <= document.getElementById('backlogPanel').clientWidth`), 'the backlog keeps its rows inside the panel');
        await tab.viewport({ width: 1366, height: 900, mobile: false });

        await click(tab, '#tabSettings');
        await sleep(200);
        await click(tab, '#settingsNavSoftware');
        await sleep(200);
        await tab.eval(`document.getElementById('useSprintsToggle').click()`);
        await sleep(1800);
        check(await tab.eval(`document.getElementById('tabBacklog').hidden === true`), 'turning sprint mode off hides the backlog tab');
        await click(tab, '#tabBoard');
        await sleep(300);
        check(await tab.eval(`document.querySelectorAll('#kanbanBoard .kanban-card').length > 2`), 'the board shows every task again');
        check(await tab.eval(`document.getElementById('boardSprintBar').hidden === true && document.getElementById('boardSprintEmpty').hidden === true`), 'the sprint bar and empty state are gone');

        await click(tab, '#tabOverview');
        await sleep(300);
        check(await tab.eval(`document.getElementById('sprintReports').hidden === true`), 'turning sprint mode off hides the reports');

        // ---------- blockers (งานขวาง) ----------
        console.log('Blockers');
        const blockColumnId = Number(testingColumnId);
        const blockA = await api(tab, `/api/projects/${softwareProject.id}/tasks`, { method: 'POST', body: JSON.stringify({ title: `งานขวาง A ${STAMP}`, kind: 'task', column_id: blockColumnId }) });
        const blockB = await api(tab, `/api/projects/${softwareProject.id}/tasks`, { method: 'POST', body: JSON.stringify({ title: `งานขวาง B ${STAMP}`, kind: 'task', column_id: blockColumnId }) });
        check(blockA.status === 201 && blockB.status === 201, 'two tasks were made for the blockers check');
        const blockKeys = await api(tab, `/api/projects/${softwareProject.id}/tasks`);
        const blockPrefix = blockKeys.body.project.key_prefix || '';
        const blockAKey = `${blockPrefix}-${blockA.body.number}`;
        const blockBKey = `${blockPrefix}-${blockB.body.number}`;

        await tab.eval(`selectProject(${softwareProject.id})`);
        await sleep(1500);
        await tab.eval(`openEditTask(${blockA.body.id})`);
        await sleep(500);
        check(await tab.eval(`document.getElementById('taskBlocksSection').hidden === false`), 'the panel shows the blockers section');
        await fill(tab, '#taskBlockRelation', 'waits');
        await fill(tab, '#taskBlockInput', blockBKey);
        await click(tab, '[data-act="addTaskBlock"]');
        await sleep(1200);
        check(await tab.eval(`document.querySelector('#taskBlocksList .dep-row .key')?.textContent`) === blockBKey, 'the blocker row appears');
        check(await tab.eval(`!!document.querySelector('.kanban-card[data-id="${blockA.body.id}"] .stuck')`), 'the waiting card shows the ติด badge');

        await tab.eval(`openEditTask(${blockB.body.id})`);
        await sleep(400);
        await fill(tab, '#taskBlockRelation', 'waits');
        await fill(tab, '#taskBlockInput', blockAKey);
        await click(tab, '[data-act="addTaskBlock"]');
        await sleep(800);
        check(await tab.eval(`document.getElementById('taskBlockError').hidden === false && document.getElementById('taskBlockError').textContent.includes('ไม่มีวันเริ่ม')`), 'asking B to wait for A is refused');

        const blockDoneColumnId = (await api(tab, `/api/projects/${softwareProject.id}/tasks`)).body.columns.find(column => column.grp === 'done').id;
        await api(tab, `/api/projects/tasks/${blockB.body.id}`, { method: 'PUT', body: JSON.stringify({ column_id: Number(blockDoneColumnId) }) });
        await tab.eval(`selectProject(${softwareProject.id})`);
        await sleep(1500);
        check(await tab.eval(`!document.querySelector('.kanban-card[data-id="${blockA.body.id}"] .stuck')`), 'the badge is gone once the blocker is done');

        await tab.eval(`openEditTask(${blockA.body.id})`);
        await sleep(400);
        await click(tab, '#taskBlocksList [data-act="removeTaskBlock"]');
        await sleep(1000);
        check(await tab.eval(`document.querySelectorAll('#taskBlocksList .dep-row').length === 0`), 'the × removes the blocker row');

        await key(tab, 'Escape');
        await sleep(300);
        await api(tab, `/api/projects/tasks/${blockA.body.id}`, { method: 'DELETE' });
        await api(tab, `/api/projects/tasks/${blockB.body.id}`, { method: 'DELETE' });

        // ---------- releases (เวอร์ชัน) ----------
        console.log('Releases');
        const relCreate = await api(tab, `/api/projects/${softwareProject.id}/releases`, { method: 'POST', body: JSON.stringify({ name: `v-e2e ${STAMP}` }) });
        check(relCreate.status === 201, 'a release is created', JSON.stringify(relCreate.body));
        const relId = relCreate.body.id;
        const relDoneColumn = (await api(tab, `/api/projects/${softwareProject.id}/tasks`)).body.columns.find(column => column.grp === 'done').id;
        const relTask = (title, kind, columnId) => api(tab, `/api/projects/${softwareProject.id}/tasks`, { method: 'POST', body: JSON.stringify({ title, kind, column_id: Number(columnId), release_id: relId }) });
        const relStory = await relTask(`เรื่องในเวอร์ชัน ${STAMP}`, 'story', relDoneColumn);
        const relBug = await relTask(`บั๊กในเวอร์ชัน ${STAMP}`, 'bug', relDoneColumn);
        const relLeft = await relTask(`งานค้างในเวอร์ชัน ${STAMP}`, 'task', testingColumnId);
        check([relStory, relBug, relLeft].every(res => res.status === 201), 'three tasks are linked to the release');

        await tab.eval(`selectProject(${softwareProject.id})`);
        await sleep(1500);
        check(await tab.eval(`document.getElementById('tabReleases').hidden === false`), 'software projects show the releases tab');
        await click(tab, '#tabReleases');
        await sleep(300);
        await tab.eval(`selectRelease(${relId})`);
        await sleep(300);
        check(await tab.eval(`document.querySelectorAll('#releaseDetail .child-row').length === 3`), 'the release lists its three tasks');
        await click(tab, `#releaseDetail [data-act="openReleaseModal"]`);
        await sleep(500);
        check(await tab.eval(`document.getElementById('releaseModal').classList.contains('active')`), 'an unfinished task opens the release dialog');
        await tab.eval(`document.querySelector('#releaseChoices input[value=""]').checked = true`);
        await click(tab, '#releaseForm button[type="submit"]');
        await sleep(2000);
        const relHeadings = await tab.eval(`[...document.querySelectorAll('#releaseDetail .changelog h4')].map(h => h.textContent.trim()).join('|')`);
        check(relHeadings === 'ของใหม่|แก้บั๊ก', 'the changelog groups the story and the bug', relHeadings);
        check(await tab.eval(`[...document.querySelectorAll('#releaseDetail .changelog li')].some(li => li.textContent.includes('บั๊กในเวอร์ชัน ${STAMP}'))`), 'the bug title is in the changelog');
        const relLeftAfter = (await api(tab, `/api/projects/${softwareProject.id}/tasks`)).body.tasks.find(task => task.id === relLeft.body.id);
        check(relLeftAfter && relLeftAfter.release_id === null, 'the unfinished task is unlinked');
        await click(tab, '#releaseDetail [data-act="copyChangelog"]');
        await sleep(500);
        check(await tab.eval(`[...document.querySelectorAll('.toast')].some(t => /คัดลอก/.test(t.textContent))`), 'the copy button answers with a toast');

        await api(tab, `/api/projects/releases/${relId}`, { method: 'DELETE' });
        for (const res of [relStory, relBug, relLeft]) await api(tab, `/api/projects/tasks/${res.body.id}`, { method: 'DELETE' });
        await click(tab, '#tabBoard');
        await sleep(200);

        // ---------- roadmap (แผนงาน) ----------
        console.log('Roadmap');
        const roadToday = await tab.eval(`document.documentElement.dataset.today`);
        const roadDayMs = 86400000;
        const roadYmd = ms => new Date(ms).toISOString().slice(0, 10);
        const roadTodayMs = Date.parse(roadToday + 'T00:00:00Z');
        const roadStart = roadYmd(roadTodayMs - 10 * roadDayMs);
        const roadDue = roadYmd(roadTodayMs + 20 * roadDayMs);
        const roadEpic = await api(tab, `/api/projects/${softwareProject.id}/tasks`, {
            method: 'POST',
            body: JSON.stringify({ title: `งานใหญ่แผนงาน ${STAMP}`, kind: 'epic', start_date: roadStart, due_date: roadDue })
        });
        check(roadEpic.status === 201, 'an epic with both dates is created', JSON.stringify(roadEpic.body));

        await tab.eval(`selectProject(${softwareProject.id})`);
        await sleep(1500);
        check(await tab.eval(`document.getElementById('tabRoadmap').hidden === false`), 'software projects show the roadmap tab');
        await click(tab, '#tabRoadmap');
        await sleep(300);
        check(await tab.eval(`document.getElementById('roadmapPanel').hidden === false`), 'the roadmap tab opens its panel');
        const roadBar = await tab.eval(`(() => {
            const el = document.querySelector('.rm-bar[data-epic="${roadEpic.body.id}"]');
            if (!el) return null;
            const r = el.getBoundingClientRect();
            return { x: r.left + r.width / 2, y: r.top + r.height / 2, width: r.width };
        })()`);
        check(!!roadBar, 'the roadmap draws a bar for the epic with dates');
        check(await tab.eval(`!!document.querySelector('.rm-today')`), 'the roadmap marks today');

        await tab.send('Input.dispatchMouseEvent', { type: 'mousePressed', x: roadBar.x, y: roadBar.y, button: 'left', buttons: 1, clickCount: 1 });
        await sleep(60);
        for (const dx of [10, 20, 30, 40]) {
            await tab.send('Input.dispatchMouseEvent', { type: 'mouseMoved', x: roadBar.x + dx, y: roadBar.y, button: 'left', buttons: 1 });
            await sleep(30);
        }
        await tab.send('Input.dispatchMouseEvent', { type: 'mouseReleased', x: roadBar.x + 40, y: roadBar.y, button: 'left', buttons: 0, clickCount: 1 });
        await sleep(2200);

        const roadAfter = (await api(tab, `/api/projects/${softwareProject.id}/tasks`)).body.tasks
            .find(task => Number(task.id) === Number(roadEpic.body.id));
        const movedStart = Math.round((Date.parse(roadAfter.start_date + 'T00:00:00Z') - Date.parse(roadStart + 'T00:00:00Z')) / roadDayMs);
        const movedDue = Math.round((Date.parse(roadAfter.due_date + 'T00:00:00Z') - Date.parse(roadDue + 'T00:00:00Z')) / roadDayMs);
        check(movedStart > 0, 'dragging the bar forward moves start_date', String(movedStart));
        check(movedStart === movedDue, 'both dates move by the same number of days', `${movedStart} vs ${movedDue}`);
        check(await tab.eval(`document.getElementById('editTaskModal').classList.contains('active') === false`), 'a drag does not open the task panel');

        await api(tab, `/api/projects/tasks/${roadEpic.body.id}`, { method: 'DELETE' });
        await click(tab, '#tabBoard');
        await sleep(200);

        // ---------- bug fields, components and links (REQ-S9, S10) ----------
        console.log('Bugs, components, links');
        const compRes = await api(tab, `/api/projects/${softwareProject.id}/components`, { method: 'POST', body: JSON.stringify({ name: `ส่วนเว็บ ${STAMP}` }) });
        check(compRes.status === 201, 'a component is created', JSON.stringify(compRes.body));
        const compId = compRes.body.id;
        const dupComp = await api(tab, `/api/projects/${softwareProject.id}/components`, { method: 'POST', body: JSON.stringify({ name: `ส่วนเว็บ ${STAMP}` }) });
        check(dupComp.status === 422, 'the same component name is refused');
        const bugRes = await api(tab, `/api/projects/${softwareProject.id}/tasks`, {
            method: 'POST',
            body: JSON.stringify({ title: `บั๊กหน้าจอ ${STAMP}`, kind: 'bug', severity: 'critical', repro_steps: 'เปิดหน้าแล้วขาวจอ', column_id: Number(testingColumnId) })
        });
        check(bugRes.status === 201, 'a bug with a severity is created', JSON.stringify(bugRes.body));
        const bugId = bugRes.body.id;
        const plainRes = await api(tab, `/api/projects/${softwareProject.id}/tasks`, { method: 'POST', body: JSON.stringify({ title: `งานปกติ ${STAMP}`, kind: 'task', column_id: Number(testingColumnId) }) });
        check(plainRes.status === 201, 'a plain task joins it');

        await tab.eval(`selectProject(${softwareProject.id})`);
        await sleep(1500);
        check(await tab.eval(`!!document.querySelector('.kanban-card[data-id="${bugId}"] .sev-critical')`), 'the bug card carries the critical badge');
        check(await tab.eval(`document.querySelectorAll('.kanban-card .sev').length`) === 1, 'and no other card shows one');

        await tab.eval(`openEditTask(${bugId})`);
        await sleep(400);
        check(await tab.eval(`document.getElementById('taskBugSection').hidden === false`), 'the bug section opens for a bug');
        check(await tab.eval(`document.getElementById('editTaskSeverity').value`) === 'critical', 'with the severity filled in');
        check(await tab.eval(`document.getElementById('taskComponentsSection').hidden === false`), 'the components section shows too');
        check(await tab.eval(`document.getElementById('taskLinksSection').hidden === false`), 'and the links section');

        await fill(tab, '#taskLinkUrl', 'javascript:alert(1)');
        await click(tab, '[data-act="addTaskLink"]');
        await sleep(400);
        check(await tab.eval(`document.getElementById('taskLinkError').hidden === false && document.getElementById('taskLinkError').textContent.includes('http')`), 'a javascript: url is refused in place');
        const goodUrl = 'https://example.test/pr/' + STAMP;
        await fill(tab, '#taskLinkUrl', goodUrl);
        await fill(tab, '#taskLinkLabel', 'PR');
        await click(tab, '[data-act="addTaskLink"]');
        await sleep(800);
        check(await tab.eval(`document.querySelectorAll('#taskLinksList .link-row').length`) === 1, 'a good link is added at once');
        check(await tab.eval(`document.querySelector('#taskLinksList .link-row a').href.startsWith(${JSON.stringify(goodUrl)})`), 'with the url as given');

        await tab.eval(`document.getElementById('taskComponentPick').value = String(${compId})`);
        await click(tab, '[data-act="addTaskComponent"]');
        await sleep(200);
        check(await tab.eval(`document.querySelectorAll('#taskComponentsList .comp-chip').length`) === 1, 'the component chip appears in the panel');
        await click(tab, '#editTaskForm button[type="submit"]');
        await sleep(1800);
        const afterSave = (await api(tab, `/api/projects/${softwareProject.id}/tasks`)).body.tasks.find(t => t.id === bugId);
        check(JSON.stringify((afterSave.component_ids || []).map(Number)) === JSON.stringify([compId]), 'saving the task stores the component');
        await key(tab, 'Escape');
        await sleep(300);

        await fill(tab, '#taskFilterSeverity', 'critical');
        await sleep(400);
        check(await tab.eval(`!!document.querySelector('.kanban-card[data-id="${bugId}"]')`), 'the severity filter keeps the critical bug');
        check(await tab.eval(`!document.querySelector('.kanban-card[data-id="${plainRes.body.id}"]')`), 'and hides the plain task');
        await fill(tab, '#taskFilterComponent', String(compId));
        await sleep(400);
        check(await tab.eval(`!!document.querySelector('.kanban-card[data-id="${bugId}"]')`), 'the component filter keeps the task carrying it');
        await fill(tab, '#taskFilterSeverity', '');
        await fill(tab, '#taskFilterComponent', '');
        await sleep(300);

        await click(tab, '#tabSettings');
        await sleep(300);
        await click(tab, '#settingsNavSoftware');
        await sleep(200);
        await fill(tab, '#componentNameInput', `ส่วนจากหน้าต่าง ${STAMP}`);
        await click(tab, '#componentAddForm button[type="submit"]');
        await sleep(1500);
        check(await tab.eval(`[...document.querySelectorAll('#componentsSettingsList .comp-chip')].some(c => c.textContent.includes('ส่วนจากหน้าต่าง ${STAMP}'))`), 'the settings form adds a component');
        check(await tab.eval(`!!document.querySelector('#taskFilterComponent option')`), 'the filter fills with the components');
        await click(tab, '#tabBoard');
        await sleep(200);

        // a guest of the share link sees the badge and the chips but no bug details or links
        const bugShare = await api(tab, `/api/projects/${softwareProject.id}/share`, { method: 'POST', body: JSON.stringify({ share_role: 'Editor' }) });
        check(bugShare.status === 200, 'a share link of the software project exists', JSON.stringify(bugShare.body));
        const bugCtx = await cdp.send('Target.createBrowserContext');
        const bugTarget = await cdp.send('Target.createTarget', { url: 'about:blank', browserContextId: bugCtx.browserContextId });
        const bugSession = (await cdp.send('Target.attachToTarget', { targetId: bugTarget.targetId, flatten: true })).sessionId;
        await cdp.send('Page.enable', {}, bugSession);
        await cdp.send('Runtime.enable', {}, bugSession);
        const peek = new Tab(cdp, bugSession);
        try {
            await peek.goto(`${BASE}/project/shared/${bugShare.body.share_token}`);
            await peek.settle();
            await sleep(800);
            check(await peek.eval(`!!document.querySelector('.kanban-card[data-id="${bugId}"] .sev-critical')`), 'a guest still sees the severity badge');
            await peek.eval(`openEditTask(${bugId})`);
            await sleep(400);
            check(await peek.eval(`document.getElementById('taskBugSection').hidden === true`), 'the bug details section is hidden from a guest');
            check(await peek.eval(`document.getElementById('taskLinksSection').hidden === true`), 'so are the external links');
            check(await peek.eval(`document.getElementById('taskComponentsSection').hidden === true`), 'and the components, whose names stay inside the team');
            const guestPut = await peek.eval(`(async () => {
                const csrf = document.querySelector('meta[name="csrf-token"]').content;
                const res = await fetch(BASE_URL + '/api/projects/tasks/${bugId}', {
                    method: 'PUT', credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf },
                    body: JSON.stringify({ severity: 'low' })
                });
                return res.status;
            })()`);
            check(guestPut === 403, 'the api refuses a guest\'s bug edit with 403');
            const guestLink = await peek.eval(`(async () => {
                const csrf = document.querySelector('meta[name="csrf-token"]').content;
                const res = await fetch(BASE_URL + '/api/projects/tasks/${bugId}/links', {
                    method: 'POST', credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf },
                    body: JSON.stringify({ url: 'https://example.test/x' })
                });
                return res.status;
            })()`);
            check(guestLink === 403, 'and a guest\'s link');
        } finally {
            await cdp.send('Target.disposeBrowserContext', { browserContextId: bugCtx.browserContextId }).catch(() => {});
        }

        await api(tab, `/api/projects/components/${compId}`, { method: 'DELETE' });
        for (const res of [bugRes, plainRes]) await api(tab, `/api/projects/tasks/${res.body.id}`, { method: 'DELETE' });
        await click(tab, '#tabBoard');
        await sleep(200);

        // ---------- marketing (การตลาด P2) ----------
        console.log('Marketing');
        const mktRes = await api(tab, '/api/projects', { method: 'POST', body: JSON.stringify({ name: `การตลาด ${STAMP}`, type: 'marketing' }) });
        check(mktRes.status === 201, 'a marketing project is created', JSON.stringify(mktRes.body));
        const mktId = mktRes.body.id;
        made.projects.push(mktId);
        await tab.goto(`${BASE}/projects?project=${mktId}`);
        await tab.settle();
        await sleep(1200);
        check(await tab.eval(`document.getElementById('tabContent').hidden === false`), 'the content calendar tab shows for a marketing project');
        check(await tab.eval(`document.getElementById('tabCampaigns').hidden === false`), 'so does the campaigns tab');
        const mktBoard = await api(tab, `/api/projects/${mktId}/tasks`);
        check(JSON.stringify((mktBoard.body.channels || []).map(c => c.name)) === JSON.stringify(['Facebook', 'Instagram', 'TikTok', 'LINE OA', 'YouTube', 'เว็บไซต์', 'อีเมล']), 'it gets the seven default channels in order');
        const mktFb = mktBoard.body.channels[0];
        const mktDone = mktBoard.body.columns.find(c => c.grp === 'done');

        const mktPost = await api(tab, `/api/projects/${mktId}/tasks`, { method: 'POST', body: JSON.stringify({ title: `โพสต์ประกาศ ${STAMP}` }) });
        check(mktPost.status === 201, 'a post is created');
        const mktGate = await api(tab, `/api/projects/tasks/${mktPost.body.id}`, { method: 'PUT', body: JSON.stringify({ column_id: Number(mktDone.id) }) });
        check(mktGate.status === 422, 'an unapproved post cannot reach the last stage', JSON.stringify(mktGate.body));
        const mktToday = await tab.eval(`document.documentElement.dataset.today`);
        const mktSet = await api(tab, `/api/projects/tasks/${mktPost.body.id}`, { method: 'PUT', body: JSON.stringify({ channel_ids: [Number(mktFb.id)], scheduled_at: `${mktToday} 09:30` }) });
        check(mktSet.status === 200, 'channels and the schedule are set', JSON.stringify(mktSet.body));

        await tab.eval(`selectProject(${mktId})`);
        await sleep(1500);
        await click(tab, '#tabContent');
        await sleep(400);
        check(await tab.eval(`document.querySelectorAll('#contentCalGrid .post-chip').length === 1`), 'the scheduled post appears on its day');
        check(await tab.eval(`!!document.querySelector('#contentCalGrid .cal-cell.today .post-chip')`), 'on the today cell');
        check(await tab.eval(`document.querySelector('#contentCalGrid .post-chip').textContent.includes('โพสต์ประกาศ')`), 'with its title');

        await tab.eval(`openEditTask(${mktPost.body.id})`);
        await sleep(400);
        check(await tab.eval(`document.getElementById('taskMarketingSection').hidden === false`), 'the marketing section opens in the panel');
        check(await tab.eval(`document.getElementById('taskChannelsList').textContent.includes('Facebook')`), 'with the channel chip');
        await click(tab, '[data-act="submitPostForApproval"]');
        await sleep(2200);
        check(await tab.eval(`!!document.querySelector('.kanban-card[data-id="${mktPost.body.id}"] .appr-pending')`), 'the pending badge lands on the card');
        await click(tab, '[data-act="approvePostNow"]');
        await sleep(2200);
        check(await tab.eval(`!!document.querySelector('.kanban-card[data-id="${mktPost.body.id}"] .appr-approved')`), 'and the approved badge replaces it');
        await key(tab, 'Escape');
        await sleep(300);
        const mktDoneOk = await api(tab, `/api/projects/tasks/${mktPost.body.id}`, { method: 'PUT', body: JSON.stringify({ column_id: Number(mktDone.id) }) });
        check(mktDoneOk.status === 200, 'an approved post reaches the last stage');

        await click(tab, '#tabCampaigns');
        await sleep(300);
        await click(tab, '#btnAddCampaign');
        await sleep(300);
        await fill(tab, '#campaignName', `แคมเปญ ${STAMP}`);
        await fill(tab, '#campaignBudget', '1000');
        await fill(tab, '#campaignSpent', '250.5');
        await fill(tab, '#campaignMetric', 'clicks');
        await fill(tab, '#campaignClicks', '2');
        await click(tab, '#campaignForm button[type="submit"]');
        await sleep(1800);
        check(await tab.eval(`document.querySelectorAll('.camp-card').length === 1`), 'the campaign card appears');
        check(await tab.eval(`[...document.querySelectorAll('.camp-card b')].some(b => b.textContent.includes('125.25'))`), 'and computes 250.50 / 2 clicks = 125.25');
        const mktCampId = (await api(tab, `/api/projects/${mktId}/tasks`)).body.campaigns?.[0]?.id;

        const mktShare = await api(tab, `/api/projects/${mktId}/share`, { method: 'POST', body: JSON.stringify({ share_role: 'Editor' }) });
        check(mktShare.status === 200, 'a share link of the marketing project exists');
        const mktCtx = await cdp.send('Target.createBrowserContext');
        const mktTarget = await cdp.send('Target.createTarget', { url: 'about:blank', browserContextId: mktCtx.browserContextId });
        const mktSession = (await cdp.send('Target.attachToTarget', { targetId: mktTarget.targetId, flatten: true })).sessionId;
        await cdp.send('Page.enable', {}, mktSession);
        await cdp.send('Runtime.enable', {}, mktSession);
        const mktPeek = new Tab(cdp, mktSession);
        try {
            await mktPeek.goto(`${BASE}/project/shared/${mktShare.body.share_token}`);
            await mktPeek.settle();
            await sleep(800);
            check(await mktPeek.eval(`document.getElementById('tabContent').hidden === false && document.getElementById('tabCampaigns').hidden === true`), 'a guest sees the calendar but not the campaigns');
            await mktPeek.eval(`openEditTask(${mktPost.body.id})`);
            await sleep(400);
            check(await mktPeek.eval(`document.getElementById('taskMarketingSection').hidden === false && document.getElementById('taskApprovalSection').hidden === true`), 'the post section opens without the approval flow');
            check(await mktPeek.eval(`document.getElementById('editTaskCampaignGroup').hidden === true`), 'and without the campaign picker');
            const mktDraft = await mktPeek.eval(`(async () => {
                const csrf = document.querySelector('meta[name="csrf-token"]').content;
                const res = await fetch(BASE_URL + '/api/projects/${mktId}/tasks', {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf },
                    body: JSON.stringify({ title: 'โพสต์ร่างของแขก' })
                });
                return res.json();
            })()`);
            check(!!mktDraft.id, 'a guest of the edit link can create a post', JSON.stringify(mktDraft));
            const guestDone = await mktPeek.eval(`(async () => {
                const csrf = document.querySelector('meta[name="csrf-token"]').content;
                const res = await fetch(BASE_URL + '/api/projects/tasks/${mktDraft.id}', {
                    method: 'PUT', credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf },
                    body: JSON.stringify({ column_id: ${mktDone.id} })
                });
                return res.status;
            })()`);
            check(guestDone === 422, 'the guest is stopped by the approval gate too', String(guestDone));
            const guestCamp = await mktPeek.eval(`(async () => {
                const csrf = document.querySelector('meta[name="csrf-token"]').content;
                const res = await fetch(BASE_URL + '/api/projects/campaigns/${mktCampId}', {
                    method: 'PUT', credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf },
                    body: JSON.stringify({ name: 'x' })
                });
                return res.status;
            })()`);
            check(guestCamp === 404, 'a campaign looks missing to a guest', String(guestCamp));
        } finally {
            await cdp.send('Target.disposeBrowserContext', { browserContextId: mktCtx.browserContextId }).catch(() => {});
        }

        await api(tab, `/api/projects/campaigns/${mktCampId}`, { method: 'DELETE' });
        await api(tab, `/api/projects/tasks/${mktPost.body.id}`, { method: 'DELETE' });
        await click(tab, '#tabBoard');
        await sleep(200);

        // ---------- accounting (บัญชี P3) ----------
        console.log('Accounting');
        const finRes = await api(tab, '/api/projects', { method: 'POST', body: JSON.stringify({ name: `บัญชี ${STAMP}`, type: 'finance' }) });
        check(finRes.status === 201, 'a finance project is created', JSON.stringify(finRes.body));
        const finId = finRes.body.id;
        made.projects.push(finId);
        await tab.goto(`${BASE}/projects?project=${finId}`);
        await tab.settle();
        await sleep(1200);
        check(await tab.eval(`document.getElementById('tabBudget').hidden === false && document.getElementById('tabExpenses').hidden === false`), 'the accounting tabs show for a finance project');
        check(await tab.eval(`document.getElementById('tabDocs').hidden === false && document.getElementById('tabContacts').hidden === false`), 'all four of them');

        await click(tab, '#tabContacts');
        await sleep(300);
        await click(tab, '#btnAddContact');
        await sleep(300);
        await fill(tab, '#contactNameInput', `ลูกค้า ${STAMP}`);
        await fill(tab, '#contactTaxId', '1234567890123');
        await click(tab, '#contactForm button[type="submit"]');
        await sleep(1500);
        check(await tab.eval(`document.querySelectorAll('#contactList .fin-row').length === 1`), 'a contact is added through the dialog');

        await click(tab, '#tabExpenses');
        await sleep(300);
        await click(tab, '#btnAddExpense');
        await sleep(300);
        await fill(tab, '#expenseTitleInput', `ค่าตกแต่ง ${STAMP}`);
        await fill(tab, '#expenseAmount', '3500');
        await click(tab, '#expenseForm button[type="submit"]');
        await sleep(1500);
        check(await tab.eval(`document.querySelectorAll('#expenseList .fin-row').length === 1`), 'an expense draft is added');
        await click(tab, '#expenseList [data-act="expenseSubmit"]');
        await sleep(2200);
        check(await tab.eval(`!!document.querySelector('#expenseList .appr-fin-pending')`), 'the pending badge shows after submit');
        await click(tab, '#expenseList [data-act="expenseApprove"]');
        await sleep(2200);
        check(await tab.eval(`!!document.querySelector('#expenseList .appr-fin-approved')`), 'and the approved badge after approval');

        await click(tab, '#tabDocs');
        await sleep(300);
        await click(tab, '#btnNewInvoice');
        await sleep(300);
        await fill(tab, '#docContact', String(1) === '0' ? '' : '');
        const contactId = (await api(tab, `/api/projects/${finId}/finance`)).body.contacts[0].id;
        await fill(tab, '#docContact', String(contactId));
        await fill(tab, '#docItems input', 'ค่าตกแต่งร้าน');
        const priceInputs = await tab.eval(`document.querySelectorAll('#docItems input').length`);
        await fill(tab, '#docItems .doc-item-row input[placeholder="ราคา"]', '12000');
        await click(tab, '#docForm button[type="submit"]');
        await sleep(1500);
        check(await tab.eval(`document.querySelectorAll('#docList .doc-card').length === 1`), 'an invoice draft is created');
        check(await tab.eval(`document.querySelector('#docList .doc-card').textContent.includes('(ร่าง)')`), 'a draft has no number yet');
        await click(tab, '#docList [data-act="issueDoc"]');
        await sleep(400);
        check(await tab.eval(`!!document.querySelector('.df-dialog[open]')`), 'issuing asks first with the DayFlow dialog');
        await click(tab, '.df-dialog[open] button[type="submit"]');
        await sleep(2000);
        check(await tab.eval(`document.querySelector('#docList .doc-card').textContent.includes('INV-')`), 'issuing assigns the run number');
        check(await tab.eval(`document.querySelector('#docList .doc-totals').textContent.includes('12,000.00')`), 'and computes the totals');

        await click(tab, '#docList [data-act="openPaymentModal"]');
        await sleep(400);
        check(await tab.eval(`document.getElementById('paymentOutstanding').textContent.includes('12,840.00')`), 'the payment dialog shows the outstanding (12000 + VAT 840)');
        await fill(tab, '#paymentAmount', '5000');
        await click(tab, '#paymentForm button[type="submit"]');
        await sleep(1500);
        check(await tab.eval(`document.querySelector('#docList .doc-card .appr-doc-partial')`) !== null, 'partial payment marks the document');
        check(await tab.eval(`document.querySelector('#docList .doc-payments').textContent.includes('5,000.00')`), 'with the payment listed');
        const finCtx = await cdp.send('Target.createBrowserContext');
        const finTarget = await cdp.send('Target.createTarget', { url: 'about:blank', browserContextId: finCtx.browserContextId });
        const finSession = (await cdp.send('Target.attachToTarget', { targetId: finTarget.targetId, flatten: true })).sessionId;
        await cdp.send('Page.enable', {}, finSession);
        await cdp.send('Runtime.enable', {}, finSession);
        const finPeek = new Tab(cdp, finSession);
        try {
            const finShare = await api(tab, `/api/projects/${finId}/share`, { method: 'POST', body: JSON.stringify({ share_role: 'Editor' }) });
            await finPeek.goto(`${BASE}/project/shared/${finShare.body.share_token}`);
            await finPeek.settle();
            await sleep(800);
            check(await finPeek.eval(`document.getElementById('tabBudget').hidden === true`), 'a guest sees no accounting tabs by default (REQ-P11)');
            const guestFin = await finPeek.eval(`fetch(BASE_URL + '/api/projects/${finId}/finance', {credentials: 'same-origin'}).then(r => r.status)`);
            check(guestFin === 404, 'and the finance api says so too');
            await api(tab, `/api/projects/${finId}/issuer`, { method: 'PUT', body: JSON.stringify({ share_show_money: 1 }) });
            await finPeek.goto(`${BASE}/project/shared/${finShare.body.share_token}`);
            await finPeek.settle();
            await sleep(800);
            check(await finPeek.eval(`document.getElementById('tabBudget').hidden === false`), 'after the owner opts in the tabs appear');
            check(await finPeek.eval(`!document.getElementById('btnAddExpense') || document.getElementById('btnAddExpense').hidden`), 'but every button stays hidden');
        } finally {
            await cdp.send('Target.disposeBrowserContext', { browserContextId: finCtx.browserContextId }).catch(() => {});
        }
        await click(tab, '#tabBoard');
        await sleep(200);

        await tab.goto(`${BASE}/projects?project=${newProject.id}`);
        await tab.settle();
        await sleep(1200);
        await click(tab, '#tabOverview');
        await sleep(300);
        check(await tab.eval(`document.getElementById('sprintReports').hidden === true`), 'a general project\'s overview has no reports');
        check(await tab.eval(`document.getElementById('tabRoadmap').hidden === true`), 'a general project has no roadmap tab');

        await tab.viewport({ width: 360, height: 800, mobile: true });
        await tab.goto(BASE + '/projects');
        await tab.settle();
        await sleep(800);
        check(await tab.eval(`document.documentElement.scrollWidth <= window.innerWidth`), 'at 360px the projects page does not scroll sideways');
        check(await tab.eval(`document.getElementById('kanbanBoard').scrollWidth > document.getElementById('kanbanBoard').clientWidth`), 'the board scrolls its columns inside itself');
        await click(tab, '#tabSettings');
        await sleep(300);
        check(await tab.eval(`document.documentElement.scrollWidth <= window.innerWidth`), 'at 360px the settings panel does not scroll sideways');
        check(await tab.eval(`document.getElementById('settingsPanel').scrollWidth <= document.getElementById('settingsPanel').clientWidth`), 'the settings panel keeps its content inside itself');

        // แผงรายละเอียดงาน (P0b): เปิดตรงจาก ?task= และปุ่มบันทึกต้องอยู่ในจอ ไม่หลุดใต้ขอบล่าง
        const panelTaskId = await tab.eval(`fetch(BASE_URL + '/api/projects/${softwareProject?.id}/tasks').then(r => r.json()).then(d => (d.tasks || [])[0]?.id || 0)`);
        await tab.goto(`${BASE}/projects?project=${softwareProject?.id}&task=${panelTaskId}`);
        await tab.settle();
        await sleep(800);
        check(await tab.eval(`document.getElementById('editTaskModal').classList.contains('active')`), 'a ?task= link opens the task panel');
        check(await tab.eval(`document.querySelector('#editTaskModal .modal-footer').getBoundingClientRect().bottom <= window.innerHeight`), 'at 360px the save button of the panel is on screen');
        await key(tab, 'Escape');
        await sleep(300);
        check(await tab.eval(`!new URL(location.href).searchParams.has('task')`), 'closing the panel takes ?task= out of the address');
        await tab.viewport({ width: 1366, height: 900, mobile: false });

        // ---------- outside the app ----------
        console.log('Outside the app');
        await tab.viewport({ width: 1366, height: 900, mobile: false });

        // Pages a signed-in person can see: an error, and the static offline notice.
        await tab.goto(BASE + '/bookmarks');
        await tab.goto(BASE + '/no-such-page-' + STAMP);
        check(await tab.eval(`document.querySelector('h1').textContent`) === 'ไม่พบหน้าที่ต้องการ', 'a missing page says so in plain words');
        check(await tab.eval(`document.querySelector('.stmt-actions .btn-primary').textContent.trim()`) === 'กลับหน้าวันนี้', 'and offers the way back to today');
        check((await tab.eval(`getComputedStyle(document.querySelector('.stmt-title')).fontFamily`)).includes('Mali'), 'in the app\'s own type, not a private stylesheet');
        await click(tab, '.stmt-actions [data-back]');
        await sleep(600);
        check(await tab.eval(`location.pathname`) === '/bookmarks', 'the back button goes back');

        await tab.goto(BASE + '/offline.html');
        check(await tab.eval(`!!document.querySelector('[data-reload]')`), 'the offline notice has a retry button');
        check(await tab.eval(`document.documentElement.dataset.day.length === 3`), 'and takes today\'s colour from the clock');
        check((await tab.eval(`getComputedStyle(document.querySelector('.stmt-title')).fontFamily`)).includes('Mali'), 'in the app\'s own type');

        // Links made for the people who open them without an account.
        await tab.goto(BASE + '/bookmarks');   // a page with a CSRF token to borrow
        const sharedFolder = await api(tab, '/api/files/folder', { method: 'POST', body: JSON.stringify({ name: `แชร์ ${STAMP}` }) });
        check(sharedFolder.status === 201, 'a folder can be made to share');
        made.files.push(sharedFolder.body.id);
        const innerFolder = await api(tab, '/api/files/folder', { method: 'POST', body: JSON.stringify({ name: `ข้างใน ${STAMP}`, parent_id: sharedFolder.body.id }) });
        const downloadShare = await api(tab, '/api/shares', { method: 'POST', body: JSON.stringify({ file_id: sharedFolder.body.id, permission: 'download' }) });
        const viewShare = await api(tab, '/api/shares', { method: 'POST', body: JSON.stringify({ file_id: sharedFolder.body.id, permission: 'view' }) });
        const emptyFolder = await api(tab, '/api/files/folder', { method: 'POST', body: JSON.stringify({ name: `ว่าง ${STAMP}` }) });
        made.files.push(emptyFolder.body.id);
        const emptyShare = await api(tab, '/api/shares', { method: 'POST', body: JSON.stringify({ file_id: emptyFolder.body.id, permission: 'view' }) });
        const menuShare = await api(tab, '/api/app-shares', { method: 'POST', body: JSON.stringify({ menus: ['tasks'], label: `ดู ${STAMP}` }) });
        check([downloadShare, viewShare, emptyShare, menuShare].every(r => r.status === 201), 'file and menu links can be made');
        const menuShareId = ((await api(tab, '/api/app-shares')).body.shares || []).find(s => s.token === menuShare.body.token)?.id;
        if (menuShareId) made.appShares.push(menuShareId);

        // A browser of its own: no cookies, so it is somebody with only the link.
        const { browserContextId } = await cdp.send('Target.createBrowserContext');
        const { targetId } = await cdp.send('Target.createTarget', { url: 'about:blank', browserContextId });
        const { sessionId } = await cdp.send('Target.attachToTarget', { targetId, flatten: true });
        await cdp.send('Page.enable', {}, sessionId);
        await cdp.send('Runtime.enable', {}, sessionId);
        const anon = new Tab(cdp, sessionId);
        await anon.send('Emulation.setTimezoneOverride', { timezoneId: process.env.E2E_TZ || 'UTC' });
        await anon.viewport({ width: 1366, height: 900, mobile: false });

        try {
            await anon.goto(BASE + '/share/' + downloadShare.body.token);
            check(await anon.eval(`document.querySelector('h1').textContent`) === `แชร์ ${STAMP}`, 'a shared folder opens under its own name');
            check(await anon.eval(`document.querySelector('.pub-bar').textContent.includes('ดูและดาวน์โหลดได้')`), 'a bar on top says what the link allows');
            check(await anon.eval(`document.querySelectorAll('.pub-row').length`) === 1, 'it lists what is inside');
            check(await anon.eval(`document.querySelector('.pub-row').textContent.includes('(โฟลเดอร์)')`), 'saying which are folders, in words a reader of the page can hear');
            check(await anon.eval(`!document.getElementById('appFlags') && !document.querySelector('script[src*="app.js"]')`), 'and carries nothing of the app');
            check(await anon.eval(`document.documentElement.scrollWidth <= window.innerWidth`), 'nothing scrolls sideways');

            await anon.goto(BASE + '/share/' + viewShare.body.token);
            check(await anon.eval(`document.querySelector('.pub-bar').textContent.includes('ดูอย่างเดียว')`), 'a view-only link says so');
            check(await anon.eval(`document.querySelectorAll('a[href*="/download/"]').length`) === 0, 'and offers no download');

            await anon.goto(BASE + '/share/' + emptyShare.body.token);
            check(await anon.eval(`document.querySelector('.empty-state-title').textContent`) === 'โฟลเดอร์นี้ยังว่างอยู่', 'an empty folder says so');

            await anon.goto(BASE + '/share/' + 'f'.repeat(64));
            check(await anon.eval(`document.querySelector('h1').textContent`) === 'ลิงก์นี้ใช้ไม่ได้แล้ว', 'a link that does not exist says it cannot be used');
            check(await anon.eval(`!document.querySelector('[data-back]')`), 'without a back button to nowhere');

            await anon.goto(BASE + '/shared/' + menuShare.body.token);
            await anon.settle();
            check(await anon.eval(`location.pathname`) === '/tasks', 'a menu link opens the page it shares');
            check(await anon.eval(`document.querySelector('.share-topbar').textContent.includes('อ่านอย่างเดียว')`), 'under a bar that says it is read-only');
            check(await anon.eval(`document.querySelector('.share-topbar-link[aria-current="page"]')?.textContent`) === 'งาน', 'and marks the page that is open');
            check(await anon.eval(`!document.getElementById('appFlags')`), 'with no index tabs');
            // เทียบกับ body ไม่ใช่ innerWidth: html จองที่แถบเลื่อนไว้เสมอ (scrollbar-gutter) แถบเต็มหน้าจึงหยุดตรงนั้น
            check(await anon.eval(`Math.round(document.querySelector('.share-topbar').getBoundingClientRect().width) === Math.round(document.body.getBoundingClientRect().width)`), 'the bar runs across the whole top');
            await anon.goto(BASE + '/exit-share');

            // ---------- sign in ----------
            const scheme = value => anon.send('Emulation.setEmulatedMedia', { features: [{ name: 'prefers-color-scheme', value }] });
            await scheme('light');
            await anon.goto(BASE + '/login');
            check(await anon.eval(`document.documentElement.dataset.theme`) === 'light', 'sign-in follows the device (light)');
            await scheme('dark');
            await sleep(200);
            check(await anon.eval(`document.documentElement.dataset.theme`) === 'dark', 'and turns dark when the device does, without a reload');
            await scheme('light');
            check(await anon.eval(`!!document.querySelector('.auth-day-number') && document.querySelector('.auth-sheet').getBoundingClientRect().left > document.querySelector('.auth-form-side').getBoundingClientRect().right`), 'today\'s calendar sheet stands beside the form');
            check(await anon.eval(`document.querySelectorAll('.auth-places li').length`) === 5, 'and says what the five places hold');
            check(await anon.eval(`getComputedStyle(document.body).backgroundColor !== getComputedStyle(document.querySelector('.auth-form-side')).backgroundColor`), 'the form lies as a page on the desk');
            check(await anon.eval(`document.querySelectorAll('label[for]').length`) >= 2, 'every field has a label tied to it');
            check(await anon.eval(`document.activeElement.id`) === 'loginIdentifier', 'the first field has focus');

            await click(anon, '#loginBtn');
            await sleep(200);
            check(await anon.eval(`!document.getElementById('loginAlert').hidden && document.getElementById('loginAlert').textContent.includes('ให้ครบ')`), 'sending nothing says what is missing');

            await fill(anon, '#loginIdentifier', 'nobody-' + STAMP);
            await fill(anon, '#loginPassword', 'wrong-password');
            await click(anon, '#loginBtn');
            await sleep(1200);
            check(await anon.eval(`!document.getElementById('loginAlert').hidden`), 'a wrong password shows an error');
            check(await anon.eval(`document.getElementById('loginBtn').textContent === 'เข้าสู่ระบบ' && !document.getElementById('loginBtn').disabled`), 'and the button is itself again');

            await click(anon, '[data-act="togglePw"]');
            check(await anon.eval(`document.getElementById('loginPassword').type === 'text' && document.querySelector('.pw-toggle').getAttribute('aria-pressed') === 'true'`), 'the show button reveals the password');

            await click(anon, '#tabRegister');
            check(await anon.eval(`document.getElementById('paneRegister').hidden === false && document.getElementById('paneLogin').hidden`), 'the register tab swaps the form');
            check(await anon.eval(`document.getElementById('tabRegister').getAttribute('aria-selected')`) === 'true', 'and is marked as selected');
            await fill(anon, '#regPassword', 'abc');
            check(await anon.eval(`document.getElementById('strengthMeter').dataset.level + document.getElementById('strengthText').textContent`) === '1อ่อน', 'a short password is called weak, in words');
            await fill(anon, '#regPassword', 'Abcdef12345!xyz');
            check(await anon.eval(`document.getElementById('strengthText').textContent`) === 'แข็งแรง', 'a long mixed one is called strong');
            await fill(anon, '#regUsername', 'a b');
            check(await anon.eval(`!document.getElementById('usernameHint').hidden`), 'a bad username is explained under its field');
            await fill(anon, '#regUsername', 'abc_123');
            check(await anon.eval(`document.getElementById('usernameHint').hidden`), 'and the explanation goes when it is right');
            await fill(anon, '#regUsername', 'nobody' + STAMP.replace(/\W/g, ''));
            await fill(anon, '#regEmail', 'nobody@example.test');
            await fill(anon, '#regConfirm', 'something else');
            await click(anon, '#registerBtn');
            await sleep(200);
            check(await anon.eval(`document.getElementById('registerAlert').textContent.includes('ไม่ตรงกัน')`), 'mismatched passwords are caught before anything is sent');

            await anon.eval(`showTwoFactorStep()`);
            check(await anon.eval(`document.getElementById('paneTwoFactor').hidden === false && document.getElementById('authTabs').hidden`), 'the two-factor step replaces the tabs');
            check(await anon.eval(`document.activeElement.id`) === 'twoFactorCode', 'with the code field focused');
            await click(anon, '#twoFactorBtn');
            await sleep(200);
            check(await anon.eval(`!document.getElementById('twoFactorAlert').hidden`), 'an empty code is refused with a message');
            await click(anon, '[data-act="cancelTwoFactor"]');
            check(await anon.eval(`document.getElementById('paneLogin').hidden === false && !document.getElementById('authTabs').hidden`), 'and the way back is there');

            await anon.viewport({ width: 375, height: 800, mobile: true });
            await anon.goto(BASE + '/login');
            check(await anon.eval(`document.documentElement.scrollWidth <= window.innerWidth`), 'on a phone nothing scrolls sideways');
            check(await anon.eval(`Math.min(...[...document.querySelectorAll('#paneLogin .btn, #paneLogin .form-control')].map(el => el.getBoundingClientRect().height))`) >= 40, 'fields and buttons are big enough to touch');
            await anon.viewport({ width: 1366, height: 900, mobile: false });

            // A real sign-in through the page, ending on today.
            await anon.goto(BASE + '/login');
            await fill(anon, '#loginIdentifier', 'shots');
            await fill(anon, '#loginPassword', accountPassword());
            await click(anon, '#loginBtn');
            await sleep(2000);
            check(await anon.eval(`location.pathname`) === '/', 'signing in through the page lands on today');
            check(await anon.eval(`!!document.getElementById('appFlags')`), 'inside the app');
        } finally {
            await cdp.send('Target.disposeBrowserContext', { browserContextId }).catch(() => {});
        }

        // ---------- a new account: the welcome, then focus from a task (REQ-21, 23, EDGE-16) ----------
        console.log('New account');
        const fresh = await cdp.send('Target.createBrowserContext');
        const freshTarget = await cdp.send('Target.createTarget', { url: 'about:blank', browserContextId: fresh.browserContextId });
        const freshSession = (await cdp.send('Target.attachToTarget', { targetId: freshTarget.targetId, flatten: true })).sessionId;
        await cdp.send('Page.enable', {}, freshSession);
        await cdp.send('Runtime.enable', {}, freshSession);
        const newbie = new Tab(cdp, freshSession);
        await newbie.send('Emulation.setTimezoneOverride', { timezoneId: process.env.E2E_TZ || 'UTC' });
        await newbie.viewport({ width: 1366, height: 900, mobile: false });
        const newbiePassword = 'Newbie-' + STAMP + '-9x';
        const welcomeOn = `!document.querySelector('[data-subsection="welcome"]').hidden`;

        try {
            await newbie.goto(BASE + '/login');
            await click(newbie, '#tabRegister');
            await fill(newbie, '#regDisplayName', 'มือใหม่');
            await fill(newbie, '#regUsername', 'newbie' + STAMP.replace(/\W/g, ''));
            await fill(newbie, '#regEmail', 'newbie-' + STAMP + '@example.test');
            await fill(newbie, '#regPassword', newbiePassword);
            await fill(newbie, '#regConfirm', newbiePassword);
            await click(newbie, '#registerBtn');
            await sleep(2500);
            await newbie.settle();
            check(await newbie.eval(`location.pathname`) === '/', 'a new account lands on today');
            check(await newbie.eval(welcomeOn), 'and is welcomed');
            check(await newbie.eval(`document.querySelectorAll('.welcome-steps li').length`) === 3, 'with three steps, no more');
            check(await newbie.eval(`document.querySelector('[data-subsection="today"]').hidden && document.querySelector('[data-subsection="empty"]').hidden`), 'instead of an empty list');

            const firstTitle = `งานแรก ${STAMP}`;
            await fill(newbie, '#welcomeAddTask', firstTitle);
            await newbie.eval(`document.getElementById('welcomeAddTask').focus()`);
            await key(newbie, 'Enter');
            await sleep(1500);
            check(!(await newbie.eval(welcomeOn)), 'the first task ends the welcome');
            check(await newbie.eval(`document.querySelector('[data-subsection="today"]').textContent.includes(${JSON.stringify(firstTitle)})`), 'and it is on today at once');
            check(await newbie.eval(`document.activeElement.id`) === 'todayAddTask', 'the cursor moves on to today\'s add line');

            const firstId = Number(await newbie.eval(`document.querySelector('[data-subsection="today"] [data-task]')?.dataset.task`));
            check(await newbie.eval(`document.querySelector('[data-task="${firstId}"] a[href$="/focus?task=${firstId}"]')?.getAttribute('aria-label')`) === `โฟกัส: ${firstTitle}`, 'the task has a focus button named for it');
            await click(newbie, `[data-task="${firstId}"] a[href$="/focus?task=${firstId}"]`);
            await sleep(1500);
            await newbie.settle();
            check(await newbie.eval(`location.pathname + location.search`) === `/focus?task=${firstId}`, 'it opens Focus');
            check(Number(await newbie.eval(`document.getElementById('selectFocusTask').value`)) === firstId, 'with that task chosen');
            check(await newbie.eval(`!document.getElementById('timerTask').hidden && document.getElementById('timerTask').textContent`) === firstTitle, 'and its name on the timer');

            // A round that ends in a moment: the page resumes a running timer from storage, as after a reload.
            await newbie.eval(`localStorage.setItem('dayflow.focus', JSON.stringify({ mode: 'work', endsAt: Date.now() + 1500, total: 60 }))`);
            await newbie.goto(`${BASE}/focus?task=${firstId}`);
            await sleep(3500);
            const round = (await api(newbie, '/api/focus')).body.sessions?.[0];
            check(Number(round?.task_id) === firstId && round?.task_title === firstTitle, 'the finished round is tied to the task', JSON.stringify(round));

            const late = (await api(newbie, '/api/tasks', { method: 'POST', body: JSON.stringify({ title: `ค้าง ${STAMP}`, quadrant: 1, due_date: '2020-01-01' }) })).body.task;
            await newbie.goto(BASE + '/');
            await newbie.settle();
            await sleep(800);
            check(await newbie.eval(`!!document.querySelector('[data-subsection="overdue"] [data-task="${late?.id}"] a[href$="/focus?task=${late?.id}"]')`), 'an overdue task has the focus button too');

            // A running round belongs to the task it started on, wherever Focus is reopened from.
            await newbie.goto(`${BASE}/focus?task=${firstId}`);
            await newbie.settle();
            await click(newbie, '#btnStartStop');
            await sleep(500);
            await newbie.goto(BASE + '/focus');
            await newbie.settle();
            check(Number(await newbie.eval(`document.getElementById('selectFocusTask').value`)) === firstId, 'a running round keeps its task when Focus is opened from the menu');
            await newbie.goto(`${BASE}/focus?task=${late?.id}`);
            await newbie.settle();
            check(Number(await newbie.eval(`document.getElementById('selectFocusTask').value`)) === firstId, 'and when another task\'s focus button is pressed mid-round');

            // Its task deleted before the page came back: the round ends under the old name, tied to nothing.
            await newbie.eval(`localStorage.setItem('dayflow.focus', JSON.stringify({ mode: 'work', endsAt: Date.now() + 1500, total: 60, task: '999999999', taskTitle: 'ลบไปแล้ว ${STAMP}' }))`);
            await newbie.goto(BASE + '/focus');
            await sleep(3500);
            const orphan = (await api(newbie, '/api/focus')).body.sessions?.[0];
            check(orphan?.task_id === null && orphan?.title === `ลบไปแล้ว ${STAMP}`, 'a round whose task is gone keeps the task\'s name', JSON.stringify(orphan));

            await api(newbie, `/api/tasks/${firstId}`, { method: 'DELETE' });
            await api(newbie, `/api/tasks/${late?.id}`, { method: 'DELETE' });
            await newbie.goto(BASE + '/');
            await newbie.settle();
            await sleep(800);
            check(!(await newbie.eval(welcomeOn)), 'deleting the first task does not bring the welcome back');
        } finally {
            await api(newbie, '/api/settings/delete', { method: 'POST', body: JSON.stringify({ password: newbiePassword, confirm_text: 'DELETE' }) }).catch(() => {});
            await cdp.send('Target.disposeBrowserContext', { browserContextId: fresh.browserContextId }).catch(() => {});
        }

        // ---------- quick note capture (โน้ต v2 REQ-N1) ----------
        console.log('Quick note');
        await tab.goto(BASE + '/notes');
        await tab.settle();
        check(await tab.eval(`!!document.querySelector('[data-act="openQuickNote"]')`), 'the topbar has the quick note button');
        await click(tab, '[data-act="openQuickNote"]');
        await sleep(200);
        check(await tab.eval(`document.getElementById('quickNoteSheet').open`), 'it opens the quick note dialog');
        await fill(tab, '#qnText', 'จดด่วนจาก e2e ' + STAMP + '\nบรรทัดเนื้อหา');
        await key(tab, 'Enter');
        await sleep(1500);
        check(await tab.eval(`!document.getElementById('quickNoteSheet').open`), 'saving closes the dialog');
        check(await tab.eval(`document.getElementById('toastContainer').textContent.includes('จดแล้ว: จดด่วนจาก e2e ' + ${JSON.stringify(STAMP)})`), 'a toast confirms it');
        const qnList = await api(tab, '/api/notes?search=' + encodeURIComponent('จดด่วนจาก e2e ' + STAMP));
        const qnFound = (qnList.body?.notes || []).find(n => n.title === 'จดด่วนจาก e2e ' + STAMP);
        check(!!qnFound, 'the note really arrived through the API');
        made.notes.push(qnFound.id);
        const qnBlocks = await api(tab, `/api/notes/${qnFound.id}/blocks`);
        check((qnBlocks.body?.blocks || []).some(b => (b.content || '').includes('บรรทัดเนื้อหา')), 'the second line became a text block');

        // the today page no longer has its own capture box; the top bar button is the only entry
        await tab.goto(BASE + '/');
        await tab.settle();
        check(await tab.eval(`document.getElementById('qcTodayText') === null`), 'the today page no longer has the capture box');
        check(await tab.eval(`!!document.querySelector('[data-act="openQuickNote"]')`), 'the topbar quick note button is still there');

        // ---------- linking with [[ (โน้ต v2 REQ-N4–N5) ----------
        await tab.goto(BASE + '/notes/' + qnFound.id);
        await tab.settle();
        await click(tab, '[data-act="addBlock"][data-args=\'["text"]\']');
        await sleep(400);
        const linkTarget = 'โน้ตเป้าหมาย ' + STAMP;
        const target = await api(tab, '/api/notes', { method: 'POST', body: JSON.stringify({ title: linkTarget }) });
        made.notes.push(target.body?.note?.id);
        // พิมพ์ [[โน้ ในบล็อกใหม่ (ตั้งเคอร์เซอร์ท้ายข้อความก่อนยิง input ให้ autocomplete เห็น)
        await tab.eval(`(() => { const el = document.querySelector('#blocksContainer .block:last-child .block-textarea');
            el.value = 'ดูเพิ่มที่ [[โน้';
            el.setSelectionRange(el.value.length, el.value.length);
            el.dispatchEvent(new Event('input', { bubbles: true }));
            return true; })()`);
        await sleep(600);
        check(await tab.eval(`!!document.querySelector('.ac-pop .ac-item')`), 'typing [[ offers the other note');
        await click(tab, '.ac-pop .ac-item');
        await sleep(400);
        check(await tab.eval(`document.querySelector('#blocksContainer .block:last-child .block-textarea').value.includes(${JSON.stringify('[[' + linkTarget + ']]')})`), 'picking fills the full [[title]]');
        await sleep(1800); // รอบันทึกอัตโนมัติส่งขึ้นเซิร์ฟเวอร์
        const targetLinks = await api(tab, `/api/notes/${target.body?.note?.id}/links`);
        check((targetLinks.body?.incoming || []).some(n => n.title === 'จดด่วนจาก e2e ' + STAMP), 'the target note sees the backlink');
        await tab.goto(BASE + '/notes/' + target.body?.note?.id);
        await tab.settle();
        check(await tab.eval(`document.getElementById('noteLinksPanel').textContent.includes('โยงมาจาก')`), 'the links panel renders');
        check(await tab.eval(`document.getElementById('noteLinksPanel').textContent.includes('จดด่วนจาก e2e ' + ${JSON.stringify(STAMP)})`), 'and names the note that linked here');

        // ---------- safe ----------
        console.log('Safe');
        const clearedSafe = await api(tab, '/api/safe/reset', { method: 'POST', body: JSON.stringify({ confirm: true }) });
        check(clearedSafe.status === 200, 'an earlier safe can be cleared before the run', JSON.stringify(clearedSafe.body));

        await tab.goto(BASE + '/safe');
        await tab.settle();
        await sleep(500);
        check(await tab.eval(`!document.querySelector('[data-safe-screen="setup"]').hidden`), 'an unset safe opens the setup screen');

        await fill(tab, '#setupPin input', '246810');
        await fill(tab, '#setupPinConfirm input', '246810');
        await fill(tab, '#setupQuestion', 'ชื่อสัตว์เลี้ยงตัวแรก');
        await fill(tab, '#setupAnswer', 'My Cat');
        await fill(tab, '#setupHint', 'เริ่มด้วย M');
        await click(tab, '#setupSubmit');
        await sleep(1200);
        check(await tab.eval(`!document.querySelector('[data-safe-screen="list"]').hidden`), 'setting up opens the list');
        check(await tab.eval(`document.getElementById('safeOpenTag').textContent.includes('15 นาที')`), 'the open tag counts down from fifteen minutes');

        const safeItemName = 'การ์ด ' + STAMP;
        const safeSecret = 'S3cret-' + STAMP;
        await click(tab, '#safeAdd');
        await sleep(250);
        check(await tab.eval(`document.getElementById('safeItemModal').classList.contains('active')`), 'add opens the item sheet');
        await fill(tab, '#safeItemName', safeItemName);
        await fill(tab, '#safeItemUsername', 'faizb');
        await fill(tab, '#safeItemSecret', safeSecret);
        await fill(tab, '#safeItemUrl', 'https://example.com');
        await click(tab, '#safeItemForm button[type="submit"]');
        await sleep(1000);
        check(await tab.eval(`!document.getElementById('safeItemModal').classList.contains('active')`), 'saving closes the sheet');
        check(await tab.eval(`document.getElementById('safeKeys').textContent.includes(${JSON.stringify(safeItemName)})`), 'the item is listed by name');
        check(await tab.eval(`!document.getElementById('safeKeys').textContent.includes(${JSON.stringify(safeSecret)})`), 'the list does not show the secret');

        await click(tab, '#safeKeys [data-act="reveal"]');
        await sleep(600);
        check(await tab.eval(`document.querySelector('#safeKeys .secret code').textContent.includes(${JSON.stringify(safeSecret)})`), '"แสดง" reveals the secret');

        await tab.viewport({ width: 375, height: 812, mobile: true });
        await sleep(300);
        check(await tab.eval(`document.documentElement.scrollWidth <= window.innerWidth`), 'the safe list fits a 375px phone');
        check(await tab.eval(`Math.min(...[...document.querySelectorAll('.safe-page .btn')].filter(b => b.offsetParent).map(b => b.getBoundingClientRect().height))`) >= 44, 'every button on the phone is at least 44px tall');
        await tab.viewport({ width: 1366, height: 900, mobile: false });
        await sleep(300);

        await click(tab, '#safeLock');
        await sleep(500);
        check(await tab.eval(`!document.querySelector('[data-safe-screen="locked"]').hidden`), 'locking returns to the PIN screen');
        check(await tab.eval(`!document.body.innerHTML.includes(${JSON.stringify(safeSecret)})`), 'locking removes the revealed secret from the page');
        await fill(tab, '#unlockPin input', '111111');
        await sleep(900);
        check(await tab.eval(`document.querySelector('#unlockPin').classList.contains('bad')`), 'a wrong PIN marks the dial');
        check(await tab.eval(`document.getElementById('unlockMsg').textContent.includes('เหลืออีก 4 ครั้ง')`), 'and says how many tries are left');

        await fill(tab, '#unlockPin input', '246810');
        await sleep(1200);
        check(await tab.eval(`!document.querySelector('[data-safe-screen="list"]').hidden`), 'the right PIN opens the list');
        check(await tab.eval(`document.getElementById('safeKeys').textContent.includes(${JSON.stringify(safeItemName)})`), 'the item survived locking');

        await click(tab, '#safeLock');
        await sleep(400);
        await click(tab, '#forgotLink');
        await sleep(300);
        check(await tab.eval(`document.getElementById('forgotQuestion').textContent`) === 'ชื่อสัตว์เลี้ยงตัวแรก', 'forgot shows the question');
        check(await tab.eval(`!document.getElementById('forgotHint').hidden`), 'and its hint');
        await fill(tab, '#forgotAnswer', 'mY cAt');
        await click(tab, '#forgotCheck');
        await sleep(1000);
        check(await tab.eval(`!document.getElementById('safeForgotPin').hidden`), 'the answer is accepted in any case');
        await fill(tab, '#recoverPin input', '135790');
        await fill(tab, '#recoverPinConfirm input', '135790');
        await click(tab, '#recoverSubmit');
        await sleep(1200);
        check(await tab.eval(`!document.querySelector('[data-safe-screen="list"]').hidden`), 'the new PIN opens the safe');
        check(await tab.eval(`document.getElementById('safeKeys').textContent.includes(${JSON.stringify(safeItemName)})`), 'the item is still there after recovery');

        await click(tab, '.desk-top [data-act="openMenuSheet"]');
        await sleep(300);
        check(await tab.eval(`(() => {
            const vault = document.querySelector('#menuSheet .menu-place[data-place="vault"]');
            return !!vault && [...vault.querySelectorAll('a[data-menu-key="safe"]')].some(a => a.textContent.trim() === 'เซฟ');
        })()`), 'the vault section of the menu sheet links to เซฟ');
        await tab.eval(`document.getElementById('menuSheet').close()`);

        const resetSafe = await api(tab, '/api/safe/reset', { method: 'POST', body: JSON.stringify({ confirm: true }) });
        check(resetSafe.status === 200, 'the safe can be reset at the end', JSON.stringify(resetSafe.body));
        await tab.goto(BASE + '/safe');
        await tab.settle();
        await sleep(500);
        check(await tab.eval(`!document.querySelector('[data-safe-screen="setup"]').hidden`), 'a reset safe is back to setup');

        // ---------- phone ----------
        console.log('Phone');
        await tab.viewport({ width: 390, height: 844, mobile: true });
        await tab.goto(BASE + '/tasks');
        await tab.settle();
        check(await tab.eval(`getComputedStyle(document.getElementById('appFlags')).position`) === 'fixed', 'the index tabs move to the bottom');
        check(await tab.eval(`document.getElementById('appFlags').getBoundingClientRect().bottom`) >= 844 - 1, 'and sit on the bottom edge');
        check(await tab.eval(`document.querySelectorAll('#appFlags .flag').length`) === 5, 'five places');
        check(await tab.eval(`document.querySelector('#appFlags [aria-current="page"] span')?.textContent`) === 'งาน', 'the current place is marked in them');
        check(await tab.eval(`Math.min(...[...document.querySelectorAll('#appFlags .flag')].map(t => t.getBoundingClientRect().height))`) >= 44, 'every tab is at least 44px tall');
        check(await tab.eval(`getComputedStyle(document.querySelector('.fab')).display`) !== 'none', 'the add button floats');

        await click(tab, '.desk-top [data-act="openMenuSheet"]');
        await sleep(300);
        check(await tab.eval(`document.getElementById('menuSheet').open`), '"ทั้งหมด" opens the menu sheet');
        check(await tab.eval(`document.querySelectorAll('#menuSheet .sheet-link').length`) >= 19, 'it lists every menu');
        await tab.eval(`document.getElementById('menuSheet').close()`);

        await click(tab, '.fab');
        await sleep(300);
        check(await tab.eval(`document.getElementById('quickSheet').open`), 'the floating add opens quick add');
        check(await tab.eval(`document.documentElement.scrollWidth <= window.innerWidth`), 'nothing scrolls sideways');
    } finally {
        // Leave the account as it was found.
        if (tab) {
            await tab.goto(BASE + '/bookmarks').catch(() => {});
            for (const id of made.tasks) await api(tab, `/api/tasks/${id}`, { method: 'DELETE' }).catch(() => {});
            for (const id of made.finance) await api(tab, `/api/finance/${id}`, { method: 'DELETE' }).catch(() => {});
            for (const id of made.todos) await api(tab, `/api/planner/todos/${id}`, { method: 'DELETE' }).catch(() => {});
            for (const id of made.subs) await api(tab, `/api/subscriptions/${id}`, { method: 'DELETE' }).catch(() => {});
            for (const id of made.stocks) await api(tab, `/api/stocks/${id}`, { method: 'DELETE' }).catch(() => {});
            for (const id of made.bookmarks) await api(tab, `/api/bookmarks/${id}`, { method: 'DELETE' }).catch(() => {});
            for (const id of made.foods) await api(tab, `/api/food-notes/${id}`, { method: 'DELETE' }).catch(() => {});
            for (const id of made.workouts) await api(tab, `/api/exercise/${id}`, { method: 'DELETE' }).catch(() => {});
            for (const id of made.skills) await api(tab, `/api/skills/${id}`, { method: 'DELETE' }).catch(() => {});
            for (const id of made.notes) await api(tab, `/api/notes/${id}`, { method: 'DELETE' }).catch(() => {});
            for (const id of made.files) await api(tab, `/api/files/${id}`, { method: 'DELETE' }).catch(() => {});
            for (const id of made.appShares) await api(tab, `/api/app-shares/${id}`, { method: 'DELETE' }).catch(() => {});
            for (const id of made.projects) await api(tab, `/api/projects/${id}`, { method: 'DELETE' }).catch(() => {});
            for (const id of made.events) await api(tab, `/api/planner/events/${id}`, { method: 'DELETE' }).catch(() => {});
            for (const id of made.focus) await api(tab, `/api/focus/${id}`, { method: 'DELETE' }).catch(() => {});
        }
        stop();
    }

    console.log(`\n${checks} checks passed`);
}

main().catch(error => { console.error('\n' + error.message); process.exit(1); });
