<?php
// =====================================================
// views/safe/index.php — หน้าตู้เซฟ
//
// เจ็ดหน้าจออยู่ใน DOM เดียวกัน: ตั้งค่า ใส่ PIN พักชั่วคราว ลืม PIN และรายการ
// assets/js/safe.js อ่านสถานะจาก /api/safe/status แล้วเปิดทีละหน้าจอ
// =====================================================
?>
<div class="safe-page" id="safePage" aria-busy="true">
    <p class="form-hint" id="safeLoading" role="status">กำลังโหลดตู้เซฟ…</p>

    <!-- 1 ตั้งค่าครั้งแรก -->
    <section class="safe-door" data-safe-screen="setup" hidden>
        <h2>ตั้งตู้เซฟ</h2>
        <p class="lead">เก็บรหัสผ่านและ API key ไว้ที่นี่ ข้อมูลเข้ารหัสไว้ เปิดได้ด้วย PIN ของคุณเท่านั้น</p>

        <p class="safe-step"><b>1</b> ตั้ง PIN ตัวเลข 6 หลัก</p>
        <div class="pin" id="setupPin" data-pin aria-label="PIN 6 หลัก">
            <i aria-hidden="true"></i><i aria-hidden="true"></i><i aria-hidden="true"></i>
            <i aria-hidden="true"></i><i aria-hidden="true"></i><i aria-hidden="true"></i>
            <input type="text" inputmode="numeric" pattern="[0-9]*" maxlength="6" autocomplete="off" aria-label="PIN 6 หลัก">
        </div>

        <p class="safe-step"><b>2</b> พิมพ์ PIN อีกครั้ง</p>
        <div class="pin" id="setupPinConfirm" data-pin aria-label="พิมพ์ PIN อีกครั้ง">
            <i aria-hidden="true"></i><i aria-hidden="true"></i><i aria-hidden="true"></i>
            <i aria-hidden="true"></i><i aria-hidden="true"></i><i aria-hidden="true"></i>
            <input type="text" inputmode="numeric" pattern="[0-9]*" maxlength="6" autocomplete="off" aria-label="พิมพ์ PIN อีกครั้ง">
        </div>

        <p class="safe-step"><b>3</b> คำถามไว้ใช้ตอนลืม PIN</p>
        <div class="form-group">
            <label class="form-label" for="setupQuestion">คำถาม</label>
            <input class="form-control" id="setupQuestion" maxlength="255" autocomplete="off" placeholder="เช่น ร้านก๋วยเตี๋ยวร้านแรกที่ไปกับแม่">
        </div>
        <div class="form-group">
            <label class="form-label" for="setupAnswer">คำตอบ</label>
            <input class="form-control" id="setupAnswer" type="password" maxlength="255" autocomplete="off">
            <p class="form-hint">พิมพ์เล็กหรือใหญ่ก็ถือว่าเหมือนกัน</p>
        </div>
        <div class="form-group">
            <label class="form-label" for="setupHint">คำใบ้ (ไม่ใส่ก็ได้)</label>
            <input class="form-control" id="setupHint" maxlength="255" autocomplete="off">
        </div>
        <p class="form-error" id="setupError" role="alert" hidden></p>
        <button class="btn btn-primary btn-block btn-lg" id="setupSubmit" type="button">ตั้งตู้เซฟ</button>
    </section>

    <!-- 2 ล็อกอยู่ -->
    <section class="safe-door" data-safe-screen="locked" hidden>
        <h2>ตู้เซฟล็อกอยู่</h2>
        <p class="lead">ใส่ PIN 6 หลัก ครบแล้วเปิดเอง</p>
        <div class="pin" id="unlockPin" data-pin aria-label="PIN 6 หลัก">
            <i aria-hidden="true"></i><i aria-hidden="true"></i><i aria-hidden="true"></i>
            <i aria-hidden="true"></i><i aria-hidden="true"></i><i aria-hidden="true"></i>
            <input type="text" inputmode="numeric" pattern="[0-9]*" maxlength="6" autocomplete="off" aria-label="PIN 6 หลัก">
        </div>
        <p class="pin-msg" id="unlockMsg" role="alert"></p>
        <div class="alt">
            <button class="btn-link" id="forgotLink" type="button">ลืม PIN</button>
            <span class="form-hint">ล็อกเองเมื่อไม่ได้ใช้ 15 นาที</span>
        </div>
    </section>

    <!-- 3 พักหลังผิดหลายครั้ง -->
    <section class="safe-door" data-safe-screen="lockout" hidden>
        <h2 id="safeWaitTitle">พักก่อน 15 นาที</h2>
        <p class="lead" id="safeWaitText"></p>
        <div class="pin" aria-hidden="true"><i></i><i></i><i></i><i></i><i></i><i></i></div>
        <div class="alt">
            <button class="btn-link" id="waitForgotLink" type="button">ลืม PIN</button>
        </div>
    </section>

    <!-- 4 ลืม PIN -->
    <section class="safe-door" data-safe-screen="forgot" hidden>
        <h2>ลืม PIN</h2>
        <p class="lead">ตอบคำถามที่คุณตั้งไว้ ถูกแล้วตั้ง PIN ใหม่ได้ ของในเซฟอยู่ครบ</p>

        <div id="safeForgotQuestion">
            <div class="q-card">
                <p class="q" id="forgotQuestion"></p>
                <p class="hint" id="forgotHint" hidden></p>
            </div>
            <div class="form-group">
                <label class="form-label" for="forgotAnswer">คำตอบ</label>
                <input class="form-control" id="forgotAnswer" type="text" maxlength="255" autocomplete="off">
            </div>
            <button class="btn btn-primary btn-block" id="forgotCheck" type="button">ตรวจคำตอบ</button>
        </div>

        <div id="safeForgotPin" hidden>
            <p class="safe-step"><b>1</b> ตั้ง PIN ใหม่ ตัวเลข 6 หลัก</p>
            <div class="pin" id="recoverPin" data-pin aria-label="PIN ใหม่ 6 หลัก">
                <i aria-hidden="true"></i><i aria-hidden="true"></i><i aria-hidden="true"></i>
                <i aria-hidden="true"></i><i aria-hidden="true"></i><i aria-hidden="true"></i>
                <input type="text" inputmode="numeric" pattern="[0-9]*" maxlength="6" autocomplete="off" aria-label="PIN ใหม่ 6 หลัก">
            </div>
            <p class="safe-step"><b>2</b> พิมพ์ PIN อีกครั้ง</p>
            <div class="pin" id="recoverPinConfirm" data-pin aria-label="พิมพ์ PIN ใหม่อีกครั้ง">
                <i aria-hidden="true"></i><i aria-hidden="true"></i><i aria-hidden="true"></i>
                <i aria-hidden="true"></i><i aria-hidden="true"></i><i aria-hidden="true"></i>
                <input type="text" inputmode="numeric" pattern="[0-9]*" maxlength="6" autocomplete="off" aria-label="พิมพ์ PIN ใหม่อีกครั้ง">
            </div>
            <button class="btn btn-primary btn-block" id="recoverSubmit" type="button">ตั้ง PIN ใหม่</button>
        </div>

        <p class="form-error" id="forgotError" role="alert" hidden></p>
        <div class="alt">
            <button class="btn-link" id="forgotBack" type="button">กลับไปใส่ PIN</button>
            <button class="btn-link safe-danger" id="resetSafe" type="button">ลืมคำตอบด้วย: ล้างตู้เซฟ</button>
        </div>
    </section>

    <!-- 5 เปิดอยู่: รายการ -->
    <section data-safe-screen="list" hidden>
        <div class="safe-head">
            <h1>เซฟ</h1>
            <div class="safe-head-actions">
                <span class="open-tag" id="safeOpenTag">เปิดอยู่</span>
                <button class="btn btn-ghost btn-sm" id="safeLock" type="button">ล็อก</button>
                <button class="btn btn-primary" id="safeAdd" type="button">
                    <svg class="icon" aria-hidden="true"><use href="#i-plus"/></svg>เพิ่มรายการ
                </button>
            </div>
        </div>

        <div class="tools" id="safeTools">
            <input class="form-control search" id="safeSearch" type="search" placeholder="ค้นชื่อ เช่น ธนาคาร, github" autocomplete="off">
            <div class="kind-filter" id="safeKindFilter" role="group" aria-label="ประเภท"></div>
        </div>

        <ul class="keys" id="safeKeys"></ul>

        <div class="empty" id="safeEmpty" hidden>
            <p>ตู้เซฟยังว่าง เก็บรหัสผ่านหรือ API key ชิ้นแรกได้เลย</p>
            <button class="btn btn-primary" id="safeEmptyAdd" type="button">+ เพิ่มรายการแรก</button>
        </div>
    </section>

    <!-- 7 เพิ่ม/แก้รายการ (กล่องแบบเดียวกับหน้าอื่น) -->
    <div class="modal-backdrop" id="safeItemModal" aria-hidden="true">
        <div class="modal modal-narrow sheet safe-sheet" role="dialog" aria-modal="true" aria-labelledby="safeItemTitle">
            <form id="safeItemForm" novalidate>
                <div class="modal-header">
                    <h2 class="modal-title" id="safeItemTitle">เพิ่มรายการ</h2>
                    <button class="modal-close" type="button" aria-label="ปิด" data-close-modal>&times;</button>
                </div>
                <div class="modal-body">
                    <div class="form-group">
                        <label class="form-label" for="safeItemName">ชื่อ</label>
                        <input class="form-control" id="safeItemName" maxlength="120" autocomplete="off" placeholder="เช่น OpenAI โปรเจกต์ DayFlow">
                    </div>
                    <div class="form-group">
                        <span class="form-label">ประเภท</span>
                        <div class="kind-pick">
                            <label><input type="radio" name="safeKind" value="password" checked><span>รหัสผ่าน</span></label>
                            <label><input type="radio" name="safeKind" value="api_key"><span>API key</span></label>
                            <label><input type="radio" name="safeKind" value="other"><span>อื่น ๆ</span></label>
                        </div>
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="safeItemUsername">ชื่อผู้ใช้ / อีเมล (ไม่ใส่ก็ได้)</label>
                        <input class="form-control" id="safeItemUsername" maxlength="255" autocomplete="off">
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="safeItemSecret">ค่าลับ</label>
                        <div class="pw-row">
                            <input class="form-control" id="safeItemSecret" type="password" maxlength="4000" autocomplete="off">
                            <button class="btn btn-ghost" id="safeSecretToggle" type="button">แสดง</button>
                        </div>
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="safeItemUrl">ลิงก์ (ไม่ใส่ก็ได้)</label>
                        <input class="form-control" id="safeItemUrl" type="url" inputmode="url" maxlength="500" autocomplete="off" placeholder="https://">
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="safeItemNote">โน้ต (ไม่ใส่ก็ได้)</label>
                        <textarea class="form-control" id="safeItemNote" rows="2" maxlength="2000"></textarea>
                    </div>
                    <p class="form-error" id="safeItemError" role="alert" hidden></p>
                </div>
                <div class="modal-footer foot">
                    <button class="btn btn-ghost safe-danger" id="safeItemDelete" type="button" hidden>ลบรายการ</button>
                    <span class="safe-foot-actions">
                        <button class="btn" type="button" data-close-modal>ยกเลิก</button>
                        <button class="btn btn-primary" type="submit">บันทึกรายการ</button>
                    </span>
                </div>
            </form>
        </div>
    </div>
</div>
