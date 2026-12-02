<?php
// =====================================================
// views/planner/index.php — the month, and the page of the day you picked
//
// The colours below are values stored with each event, not interface colours:
// a person picks one when they save an event, and the page only passes it on as
// --ev. assets/js/planner.js draws the grid and the day sheet.
// =====================================================

$eventColors = [
    '#3b82f6' => 'น้ำเงิน', '#10b981' => 'เขียว', '#f97316' => 'ส้ม',
    '#f43f5e' => 'ชมพูแดง', '#8b5cf6' => 'ม่วง', '#64748b' => 'เทา',
];
$repeatOptions = ['none' => 'ไม่ทำซ้ำ', 'daily' => 'ทุกวัน', 'weekly' => 'ทุกสัปดาห์', 'monthly' => 'ทุกเดือน', 'yearly' => 'ทุกปี'];
// A share link is for looking: the calendar can be read and exported, not changed.
$readOnly = Auth::isReadOnly();
// ลิงก์ดาวน์โหลด .ics เปิดโดยไม่ผ่าน apiFetch จึงต้องพา ?share= มาด้วย
// ไม่งั้นผู้ใช้ที่ล็อกอินอยู่จะหลุดออกจากโหมดแชร์ตอนกดดาวน์โหลด
$exportShareQuery = $readOnly && Auth::shareToken() !== ''
    ? '?share=' . rawurlencode(Auth::shareToken()) : '';
?>
<div class="page-head">
    <div>
        <h1>แพลนเนอร์</h1>
        <p class="sub" id="plannerTally" aria-live="polite">กำลังโหลดปฏิทิน…</p>
    </div>
    <div class="page-head-actions">
        <?php if ($readOnly): ?>
        <a class="btn btn-ghost" href="<?= APP_URL ?>/api/planner/events/export.ics<?= $exportShareQuery ?>"
           title="ดาวน์โหลดปฏิทินเป็นไฟล์ .ics เพื่อนำเข้า Google Calendar หรือ Apple Calendar">ส่งออก .ics</a>
        <?php else: ?>
        <?php // ปุ่มเดียวเปิดเมนูเล็ก (Popover API ของเบราว์เซอร์ ปิดเองเมื่อกดที่อื่นหรือกด Esc) REQ-9 ?>
        <button class="btn btn-ghost" type="button" popovertarget="icsMenu" id="icsMenuBtn">นำเข้า/ส่งออก</button>
        <div class="ics-menu" id="icsMenu" popover>
            <a class="ics-menu-item" href="<?= APP_URL ?>/api/planner/events/export.ics">ส่งออกเป็นไฟล์ .ics
                <small>เปิดต่อใน Google Calendar หรือ Apple Calendar</small></a>
            <button class="ics-menu-item" type="button" data-click="#icsFile" popovertarget="icsMenu" popovertargetaction="hide">นำเข้าจากไฟล์ .ics
                <small>เพิ่มกิจกรรมจากปฏิทินอื่น</small></button>
        </div>
        <input type="file" id="icsFile" class="sr-only" accept=".ics,text/calendar" tabindex="-1" aria-label="เลือกไฟล์ .ics"
               data-act="importIcs" data-args="[&quot;$el&quot;]" data-on="change">
        <button class="btn btn-primary" type="button" data-act="openAddEvent"><svg class="icon" aria-hidden="true"><use href="#i-plus"/></svg>เพิ่มกิจกรรม</button>
        <?php endif; ?>
    </div>
</div>

<div class="planner-layout">
    <section class="month" aria-labelledby="calMonthLabel">
        <div class="month-nav">
            <button class="icon-btn" type="button" data-act="prevMonth" aria-label="เดือนก่อน">&lsaquo;</button>
            <h2 class="month-label" id="calMonthLabel"></h2>
            <button class="icon-btn" type="button" data-act="nextMonth" aria-label="เดือนถัดไป">&rsaquo;</button>
        </div>
        <div id="monthError" role="alert" hidden></div>
        <div id="calendarGrid" class="calendar-grid"></div>
    </section>

    <!-- The page of the day: it turns over when another day is picked. -->
    <aside class="day-sheet" id="daySheet" aria-label="รายละเอียดของวันที่เลือก">
        <div class="day-sheet-head">
            <div class="date-block" aria-hidden="true"><span class="d" id="dayNum"></span><span class="m" id="dayMon"></span></div>
            <div>
                <h2 id="dayPanelDate">กำลังโหลด…</h2>
                <p class="sub" id="dayPanelSub"></p>
            </div>
        </div>

        <section class="sec" aria-labelledby="dayEventsTitle">
            <div class="sec-head"><h2 id="dayEventsTitle">กิจกรรม</h2></div>
            <div id="dayEvents"></div>
        </section>

        <section class="sec" aria-labelledby="dayTodosTitle">
            <div class="sec-head"><h2 id="dayTodosTitle">สิ่งที่ต้องทำ</h2></div>
            <div id="dayTodos"></div>
            <?php if (!$readOnly): ?>
            <form class="add-row" data-act="addTodo">
                <span class="plus" aria-hidden="true">+</span>
                <label class="sr-only" for="todoInput">เพิ่มสิ่งที่ต้องทำในวันนี้</label>
                <input type="text" id="todoInput" placeholder="เพิ่มสิ่งที่ต้องทำ แล้วกด Enter" maxlength="255" autocomplete="off">
            </form>
            <?php endif; ?>
        </section>
    </aside>
</div>

<?php if (!$readOnly): ?>
<!-- Event Create/Edit Modal -->
<div class="modal-backdrop" id="eventModal" aria-hidden="true" data-remind-default="<?= h($remindDefault) ?>">
    <div class="modal" role="dialog" aria-labelledby="eventModalTitle">
        <div class="modal-header">
            <h2 class="modal-title" id="eventModalTitle">เพิ่มกิจกรรม</h2>
            <button class="modal-close" type="button" aria-label="ปิด">&times;</button>
        </div>
        <div class="modal-body">
            <input type="hidden" id="editEventId">
            <div class="form-group">
                <label class="form-label" for="eventTitle">ชื่อกิจกรรม</label>
                <input type="text" class="form-control" id="eventTitle" placeholder="เช่น ประชุมทีม, วิ่ง 5 กม." maxlength="255">
            </div>
            <div class="form-group">
                <label class="form-label" for="eventDesc">รายละเอียด</label>
                <textarea class="form-control" id="eventDesc" rows="2"></textarea>
            </div>

            <div class="form-group">
                <span class="form-label" id="eventColorLabel">สีของกิจกรรม</span>
                <div class="event-color-selector" role="radiogroup" aria-labelledby="eventColorLabel">
                    <input type="hidden" id="eventColor" value="#3b82f6">
                    <?php foreach ($eventColors as $hex => $name): ?>
                    <button type="button" class="color-dot<?= $hex === '#3b82f6' ? ' active' : '' ?>" role="radio"
                            aria-checked="<?= $hex === '#3b82f6' ? 'true' : 'false' ?>" aria-label="<?= h($name) ?>"
                            data-color="<?= h($hex) ?>" style="--ev: <?= h($hex) ?>"></button>
                    <?php endforeach; ?>
                </div>
            </div>

            <div class="form-group">
                <label class="flex items-center gap-3 cursor-pointer">
                    <input type="checkbox" id="eventAllDay" data-act="toggleAllDay" data-args="[&quot;$checked&quot;]" data-on="change">
                    <span>กิจกรรมทั้งวัน</span>
                </label>
            </div>
            <div class="form-row" id="dateTimeFields">
                <div class="form-group">
                    <label class="form-label" for="eventStart">เริ่ม</label>
                    <input type="datetime-local" class="form-control" id="eventStart">
                </div>
                <div class="form-group">
                    <label class="form-label" for="eventEnd">สิ้นสุด</label>
                    <input type="datetime-local" class="form-control" id="eventEnd">
                </div>
            </div>
            <div class="form-row" id="dateOnlyFields" hidden>
                <div class="form-group">
                    <label class="form-label" for="eventDate">วันที่</label>
                    <input type="date" class="form-control" id="eventDate">
                </div>
            </div>
            <div class="form-row">
                <div class="form-group">
                    <label class="form-label" for="eventRepeat">ทำซ้ำ</label>
                    <select class="form-control" id="eventRepeat">
                        <?php foreach ($repeatOptions as $value => $text): ?>
                        <option value="<?= $value ?>"><?= h($text) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group">
                    <label class="form-label" for="eventRepeatUntil">ทำซ้ำถึงวันที่</label>
                    <input type="date" class="form-control" id="eventRepeatUntil">
                    <p class="form-hint">ไม่ใส่ = ไม่สิ้นสุด</p>
                </div>
            </div>
            <p class="form-hint" id="eventRepeatHint" hidden>แก้ไขหรือลบจะมีผลกับทุกครั้งในชุดนี้</p>
            <fieldset class="form-group">
                <legend class="form-label">แจ้งเตือนล่วงหน้า</legend>
                <div class="check-list">
                    <?php foreach ([0 => 'วันนี้', 1 => 'ก่อน 1 วัน', 3 => 'ก่อน 3 วัน', 7 => 'ก่อน 7 วัน'] as $value => $text): ?>
                    <label class="settings-check"><input type="checkbox" class="event-remind-day" name="remind_days[]" value="<?= $value ?>"> <?= h($text) ?></label>
                    <?php endforeach; ?>
                </div>
            </fieldset>
        </div>
        <div class="modal-footer">
            <button class="btn btn-danger mr-auto" type="button" id="deleteEventBtn" data-act="deleteEvent" hidden>ลบกิจกรรม</button>
            <button class="btn" type="button" data-close-modal>ยกเลิก</button>
            <button class="btn btn-primary" type="button" data-act="saveEvent">บันทึกกิจกรรม</button>
        </div>
    </div>
</div>
<?php endif; ?>
