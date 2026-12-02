# คู่มือส่งมอบ: แจ้งเตือนล่วงหน้าตามวันที่ตั้ง (แพลนเนอร์ + รายจ่ายประจำ)

| รายการ | ค่า |
| --- | --- |
| เวอร์ชัน | 1.0 |
| วันที่ส่งมอบ | 2026-12-02 |
| branch / commit | opencode/event-reminders @ ดูภาคผนวก ก |
| รีไควร์เมนต์ | docs/requirements/event-reminders.md |
| สถานะ | พร้อมใช้ (ยังไม่ merge และยังไม่ deploy) |

## 1. สรุปสิ่งที่ส่งมอบ
เจ้าของบัญชีเลือกได้ทีละรายการว่าจะให้เตือนก่อนกี่วัน (วันนี้ / ก่อน 1 / 3 / 7 วัน เลือกได้หลายค่า) ทั้งกิจกรรมในแพลนเนอร์และรายจ่ายประจำ ทั้งทาง Telegram และการแจ้งเตือนบนเบราว์เซอร์ (Web Push) ตั้งค่าเริ่มของรายการใหม่ได้ในหน้าตั้งค่า และสร้างรายการใหม่จะไม่ส่ง Telegram ทันทีอีกแล้ว

## 2. ตารางตรวจย้อนรีไควร์เมนต์
| รหัส | รีไควร์เมนต์ | ทำที่ไหน | ตรวจยังไง | ผล |
| --- | --- | --- | --- | --- |
| REQ-1 | ช่องติ๊กในฟอร์มกิจกรรม | views/planner/index.php, public/assets/js/planner.js | e2e "and the reminder days that were ticked" + integration event_reminders | ผ่าน (รันแล้ว) |
| REQ-2 | Telegram แจ้งกิจกรรมตามวันที่ติ๊ก หัวข้อบอกจำนวนวัน | cron.php ส่วน A, CalendarEvent::dueReminders | integration event_reminders + สคริปต์ลองกฎข้ามวัน | ผ่าน (รันแล้ว, ไม่ได้ส่ง Telegram จริง) |
| REQ-3 | แต่ละรอบแจ้งครั้งเดียว ไม่บังรอบอื่น | cron.php (planner_d<วัน>, subscription_d<วัน>) | ลองกฎวันที่ 2 → 3 ได้ "พรุ่งนี้" แล้ว "วันนี้" | ผ่าน (รันแล้ว) |
| REQ-4 | กิจกรรมซ้ำแจ้งทุกครั้ง | CalendarEvent::dueReminders | กิจกรรมทุกสัปดาห์เริ่ม 4 วันก่อน ได้ "อีก 3 วัน" | ผ่าน (รันแล้ว) |
| REQ-5 | ไม่แจ้งตอนสร้าง และเอาตัวเลือกออกจากหน้าตั้งค่า | PlannerController, SubscriptionController, views/settings | อ่าน diff, grep ไม่เหลือผู้ส่ง 'planner' / 'subscription' | ผ่าน (อนุมาน) |
| REQ-6 | ค่าเริ่มสองชุดในหน้าตั้งค่า | SettingsController::apiReminderDefaults, User::reminderDefaults | e2e "Reminder defaults" รวมกรณีค่าว่าง + integration settings | ผ่าน (รันแล้ว) |
| REQ-7 | Web Push ใช้กฎเดียวกัน | core/NotificationDigest.php | integration push_reminders + เรียก pendingFor จริง | ผ่าน (รันแล้ว) |
| REQ-8 | ตัวเลือกปิดทั้งหมวดยังใช้ได้ ชื่อใหม่ | views/settings/index.php, cron.php ($notifyPlanner, $notifySub) | อ่าน diff (เงื่อนไขเดิมไม่ถูกแตะ) | ผ่าน (อนุมาน) |
| REQ-9 | ฟอร์มรายจ่ายประจำใช้ช่องติ๊ก | views/subscriptions/index.php, subscriptions.js | e2e "with the ticked reminder days" + integration subscription_reminders | ผ่าน (รันแล้ว) |
| REQ-10 | ไฮไลต์ใกล้ครบกำหนดใช้ค่ามากสุด | Subscription::create/update ตั้ง alert_days | e2e ได้ alert_days 7 เมื่อติ๊ก 1,3,7 | ผ่าน (รันแล้ว) |
| EDGE-1 | กิจกรรมเดิมไม่แจ้ง | migration 051 (ค่าเริ่ม '') | SHOW COLUMNS | ผ่าน (รันแล้ว) |
| EDGE-2 | ไม่แจ้งย้อนหลัง | dueReminders เทียบวันตรง | กิจกรรมอีก 5 วันติ๊ก 7 ไม่ขึ้น | ผ่าน (รันแล้ว) |
| EDGE-3 | cron หยุดแล้วไม่ส่งตามหลัง | dueReminders เทียบวันตรง | อนุมานจากกฎเดียวกับ EDGE-2 | ผ่าน (อนุมาน) |
| EDGE-4 | เลื่อนวันแล้วแจ้งใหม่ | กุญแจกันซ้ำมีวันที่ของรายการ | กด "จ่ายแล้ว" แล้ววันที่ติ๊กยังอยู่ วันใหม่เป็นกุญแจใหม่ | ผ่าน (รันแล้ว) |
| EDGE-5 | ค่านอกชุดถูกตัด | ReminderDays::normalize | unit reminder_days, ส่ง 9 แล้วได้ 1,7 | ผ่าน (รันแล้ว) |
| EDGE-6 | ไม่ติ๊กเลย = ไม่แจ้ง | dueReminders กรอง remind_days <> '' | integration event/subscription/push | ผ่าน (รันแล้ว) |
| EDGE-7 | Push รอบวันนี้ที่เลยเวลาไม่ขึ้น ยกเว้นทั้งวัน | NotificationDigest | integration push_reminders (e, f) | ผ่าน (รันแล้ว) |
| EDGE-8 | รายจ่ายประจำเดิมแปลงจาก alert_days | migration 051, ReminderDays::fromAlertDays, AccountData | SHOW ค่าหลัง migrate, integration account_data | ผ่าน (รันแล้ว) |
| EDGE-9 | รายการปิดใช้งานไม่แจ้ง | Subscription::dueReminders (is_active = 1) | integration subscription_reminders | ผ่าน (รันแล้ว) |

## 3. การเปลี่ยนจากรีไควร์เมนต์เดิม
| CR | เปลี่ยนอะไร | เพราะอะไร | อนุมัติโดย |
| --- | --- | --- | --- |
| - | เพิ่มรายจ่ายประจำเข้าขอบเขต | ผู้ใช้สั่งในแชทก่อนเริ่มลงมือ (ประวัติการเปลี่ยนในไฟล์รีไควร์เมนต์) | ผู้ใช้ |
| - | นำเข้า backup เก่าแปลง alert_days เป็น remind_days | เจอระหว่างตรวจขั้น 2 ว่าบิลจะเงียบหลังกู้ไฟล์เก่า ขัดกับเจตนาของ EDGE-8 | Claude ตัดสินเอง (เทคนิค ย้อนได้) |

## 4. ความต้องการของระบบและการติดตั้ง
- ไม่มีตัวแปรสภาพแวดล้อมใหม่ ไม่มี dependency ใหม่
- ต้องรัน migration 051 หนึ่งครั้ง: `docker exec dayflow-app php /var/www/html/scripts/migrate.php` (รันแล้ว บน :8095) รันซ้ำด้วย `--force` ได้โดยไม่เขียนทับค่าที่ผู้ใช้ตั้ง (รันแล้ว)

## 5. การรันและการนำขึ้นระบบ
ไม่มีขั้นพิเศษ deploy ตามปกติแล้วรัน migration ตัว cron worker เดิมรันทุก 5 นาทีเหมือนเดิม การ deploy เป็นหน้าที่ของเจ้าของ (ยังไม่ได้รัน)

## 6. คู่มือการใช้งาน
1. ตั้งค่าเริ่ม: ตั้งค่า → Telegram → "ค่าเริ่มของการแจ้งเตือนล่วงหน้า" ติ๊กสองแถว (กิจกรรมใหม่ / รายจ่ายประจำใหม่) แล้วกด "บันทึกค่าเริ่ม"
2. กิจกรรม: แพลนเนอร์ → เพิ่มหรือแก้กิจกรรม → "แจ้งเตือนล่วงหน้า" ติ๊กวันนี้ / ก่อน 1 / 3 / 7 วัน → บันทึก
3. รายจ่ายประจำ: รายจ่ายประจำ → เพิ่มหรือแก้รายการ → "แจ้งเตือนล่วงหน้า" → บันทึก
4. ปิดทั้งหมวด: ตั้งค่า → Telegram → เอาติ๊กออกจาก "กิจกรรมแพลนเนอร์ (ตามวันที่ตั้งในแต่ละกิจกรรม)" หรือ "รายจ่ายประจำ (ตามวันที่ตั้งในแต่ละรายการ)"
5. ข้อความที่จะได้: "กิจกรรมอีก 7 วัน", "กิจกรรมพรุ่งนี้", "กิจกรรมวันนี้", "บิลอีก 3 วัน", "บิลวันนี้" ฯลฯ ส่งรอบแรกของ cron หลังเที่ยงคืนตามเขตเวลาของผู้ใช้

## 7. โครงสร้างระบบสำหรับผู้ดูแล
```
ฟอร์ม (planner.js / subscriptions.js) --remind_days[]--> Controller --ReminderDays::normalize--> DB (CSV เช่น "0,1,7")
cron.php ---------> CalendarEvent::dueReminders / Subscription::dueReminders --> Telegram (กันซ้ำด้วย telegram_cron_logs)
PushController --> NotificationDigest::pendingFor --> dueReminders ชุดเดียวกัน --> Web Push
```
- `core/ReminderDays.php` ชุดวัน 0/1/3/7, normalize, parse, label, fromAlertDays
- `CalendarEvent::dueReminders`, `Subscription::dueReminders` กฎกลาง "วันของรายการ − วันล่วงหน้า = วันนี้"
- `sql/migrations/051_reminder_days.sql` เพิ่ม `calendar_events.remind_days`, `subscriptions.remind_days` (+ แปลงของเดิม), `user_settings.event_remind_default`, `user_settings.subscription_remind_default`
- `subscriptions.alert_days` ยังอยู่ แต่เป็นค่าคำนวณ (ค่ามากสุดของ remind_days) เพื่อไฮไลต์เดิม ห้ามให้ผู้ใช้แก้ตรง
- ระวัง: กุญแจกันส่งซ้ำคือ `item_type = planner_d<วัน> / subscription_d<วัน>` + วันของรายการ ถ้าเปลี่ยนรูปแบบนี้ ข้อความจะส่งซ้ำในวันที่ deploy

## 8. การทดสอบ
- คำสั่ง: `docker exec dayflow-app php /var/www/html/tests/run.php http://localhost` และ `node scripts/e2e-shell.mjs --base http://localhost:8095`
- ผลล่าสุด (รันแล้ว 2026-12-02 หลัง commit 615af30): PHP `803 passed, 0 failed`, e2e `574 checks passed`, PHPStan `[OK] No errors`, check-css ผ่าน
- ตรวจกับข้อมูลจริงแล้ว: ลองกฎข้ามวันทั้งกิจกรรมและบิล, กด "จ่ายแล้ว", เรียกรายการ Push จริง, migration สองรอบ
- ยังไม่ได้ทดสอบ: ส่ง Telegram จริงหลังงานนี้ (ตั้งใจไม่รัน cron เพราะบัญชีทดสอบส่งข้อความจริง), หน้าจอบนมือถือจริง

## 9. ข้อจำกัด ความเสี่ยง และหนี้เทคนิค
- ไม่ทำรอบนี้: เลือกเวลาส่ง, วันอื่นนอกจาก 0/1/3/7, วันแจ้งเตือนในไฟล์ส่งออก .ics
- สมมติฐาน Q-1: กิจกรรมวันนี้ที่เพิ่งสร้างพร้อมติ๊ก "วันนี้" ได้แจ้งใน cron รอบถัดไป (ภายใน 5 นาที)
- สมมติฐาน Q-2: ค่าเริ่มรายจ่ายใหม่ 1 + 3 วัน และแปลงของเดิมเป็นค่าเดียว (14→7, 5→3)
- วันที่ deploy: กิจกรรมเดิมทั้งหมดเงียบจนกว่าผู้ใช้จะติ๊ก (ผู้ใช้เลือก)

## 10. การย้อนกลับ
ย้อนโค้ดด้วย git ได้ คอลัมน์ใหม่ทั้ง 4 ไม่กระทบโค้ดเดิมถ้าปล่อยไว้ ถ้าย้อนโค้ด `subscriptions.alert_days` ยังมีค่าใช้ได้ (คำนวณไว้ทุกครั้งที่บันทึก) ไม่มีข้อมูลที่ย้อนไม่ได้

## 11. สิ่งที่ผู้ใช้ต้องทำเอง
- รีวิวแล้วตัดสินใจเปิด PR / merge branch `opencode/event-reminders`
- deploy และรัน migration บนเซิร์ฟเวอร์จริง
- หลัง deploy เข้าไปติ๊กวันแจ้งเตือนให้กิจกรรมเดิมที่ยังอยากให้เตือน

## 12. การตัดสินใจสำคัญ
| เรื่อง | เลือกอะไร | ใครตัดสิน | เหตุผล |
| --- | --- | --- | --- |
| ตั้งที่ไหน | รายรายการ + ค่าเริ่มในหน้าตั้งค่า | ผู้ใช้ | ยืดหยุ่นต่อรายการ |
| ตัวเลือกวัน | วันนี้ / 1 / 3 / 7 เลือกหลายค่า | ผู้ใช้ | ตามที่ขอ |
| แจ้งตอนสร้าง | ลบทิ้ง | ผู้ใช้ | ไม่มีประโยชน์ |
| กิจกรรมเดิม | ไม่แจ้งจนกว่าจะตั้ง | ผู้ใช้ | |
| Web Push | ใช้กฎเดียวกัน | ผู้ใช้ | |
| รายจ่ายประจำเดิม | แปลงจาก alert_days | Claude | เรื่องเงิน ไม่ควรเงียบหลังอัปเดต |
| เก็บเป็น CSV ใน VARCHAR | แทนตารางแยก | Claude | ค่าน้อย ไม่ต้อง join |
| กุญแจกันซ้ำ | ต่อท้าย item_type ด้วยจำนวนวัน | Claude | ไม่ต้องแก้ schema ของ telegram_cron_logs |

## 13. งานถัดไปที่แนะนำ
- เลือกเวลาส่งแจ้งเตือน (ตอนนี้ส่งหลังเที่ยงคืน)
- `models/Subscription.php::renew()` เรียก `Recurrence` โดยไม่ `require_once` เอง ใช้ได้บนเว็บเพราะ autoloader แต่สคริปต์ CLI ที่เรียกจะล้ม (ของเดิม ไม่ได้แก้ในงานนี้)
- ข้อเสนอเพิ่มใน CLAUDE.md: "อย่ารัน cron.php ตอนทดสอบ เพราะบัญชีใน DB ทดสอบตั้ง Telegram จริงไว้และจะส่งข้อความออกจริง"

## ภาคผนวก ก. รายการ commit
```
615af30 feat(push): web push follows the same reminder days as Telegram
0c8a89d feat(settings): default reminder days for new events and charges
b0f0d8c feat(subscriptions): per-charge reminder days and no Telegram on create
bb14e2b feat(planner): per-event reminder days and no Telegram on create
26a350b docs(requirements): per-item reminder days for planner and subscriptions
```

## ภาคผนวก ข. ประวัติเวอร์ชัน
| เวอร์ชัน | วันที่ | เปลี่ยนอะไร |
| --- | --- | --- |
| 1.0 | 2026-12-02 | ส่งมอบครั้งแรก |
