<?php
// =====================================================
// views/projects/print.php — หน้าพิมพ์ใบเสนอราคา/ใบแจ้งหนี้ A4 (REQ-F10)
//
// สั่งพิมพ์/บันทึก PDF ผ่านการพิมพ์ของเบราว์เซอร์ (สเปกหัวข้อ 9: ไม่ใช้
// ไลบรารีสร้าง PDF ฝั่งเซิร์ฟเวอร์) หน้านี้ไม่ใช้ layout ของแอป จึงไม่มี
// เมนูแอปติดไปในกระดาษ ตัวเลขชิดขวา ฟอนต์ไทยของแอป (Anuphan)
// ผู้เรียก: ProjectFinanceController::printView — เปิดได้เฉพาะทีมในโปรเจกต์
//
// ตัวแปรที่ต้องมี: $document (payload จาก ProjectDocument::listForProject)
//                 $issuer (name, address, tax_id, branch, has_logo, logo_url)
// =====================================================

/** @var array<string, mixed> $document */
/** @var array<string, mixed> $issuer */

$pageTitle = 'พิมพ์เอกสาร';
$docType = (string)$document['doc_type'];
$docTypeName = $docType === 'invoice' ? 'ใบแจ้งหนี้' : 'ใบเสนอราคา';
$docNumber = (string)($document['doc_number'] ?? '');
$vatMode = (string)$document['vat_mode'];
$items = $document['items'] ?? [];
$bahtTextLine = ProjectDocument::bahtText((string)$document['net_total']);
?>
<!DOCTYPE html>
<html lang="th">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= htmlspecialchars($docTypeName . ' ' . $docNumber) ?> — DayFlow</title>
<link rel="stylesheet" href="<?= APP_URL ?>/assets/css/fonts.css">
<style>
/* หน้าพิมพ์ใช้สไตล์ของตัวเอง (ต่างจากหน้าแอป) พื้นขาวล้วนสำหรับกระดาษ A4 */
* { margin: 0; padding: 0; box-sizing: border-box; }
body {
    font: 14px/1.7 "Anuphan", system-ui, sans-serif;
    color: #1a1a1a;
    background: #e8e8e8;
    padding: 24px 0;
}
.sheet {
    width: 210mm;
    min-height: 297mm;
    margin: 0 auto;
    padding: 18mm 16mm;
    background: #fff;
    box-shadow: 0 2px 12px rgb(0 0 0 / .18);
}
.doc-head {
    display: flex;
    gap: 16px;
    align-items: flex-start;
    justify-content: space-between;
    border-bottom: 2px solid #1a1a1a;
    padding-bottom: 14px;
}
.issuer img { max-height: 64px; max-width: 180px; margin-bottom: 8px; }
.issuer h2 { font-size: 18px; }
.issuer p { font-size: 12px; color: #333; }
.doc-title {
    text-align: center;
    min-width: 180px;
}
.doc-title h1 {
    display: inline-block;
    font-size: 22px;
    padding: 4px 18px;
    border: 1.5px solid #1a1a1a;
    border-radius: 6px;
}
.doc-title p { font-size: 13px; margin-top: 6px; font-variant-numeric: tabular-nums; }
.doc-meta {
    display: flex;
    gap: 24px;
    justify-content: space-between;
    margin: 14px 0;
    font-size: 13px;
}
.doc-meta h3 { font-size: 14px; margin-bottom: 2px; }
.doc-meta .num { text-align: right; }
.doc-meta .num p { font-variant-numeric: tabular-nums; }
table.items {
    width: 100%;
    border-collapse: collapse;
    margin-top: 6px;
    font-size: 13px;
}
table.items th, table.items td {
    border: 1px solid #555;
    padding: 6px 8px;
    text-align: left;
}
table.items th { background: #f2f2f2; }
table.items td.n, table.items th.n { text-align: right; font-variant-numeric: tabular-nums; }
table.items td.c { text-align: center; }
/* ความกว้างคงที่ของคอลัมน์เลข (เคยเขียน inline ที่ th) */
table.items th.w-seq   { width: 8mm; }
table.items th.w-qty   { width: 20mm; }
table.items th.w-price { width: 26mm; }
table.items th.w-disc  { width: 22mm; }
table.items th.w-total { width: 26mm; }
.totals {
    margin-top: 12px;
    margin-left: auto;
    width: 62mm;
    font-size: 13px;
}
.totals p {
    display: flex;
    justify-content: space-between;
    padding: 3px 0;
    font-variant-numeric: tabular-nums;
}
.totals p.grand {
    border-top: 1.5px solid #1a1a1a;
    margin-top: 4px;
    padding-top: 6px;
    font-weight: 700;
    font-size: 15px;
}
.baht-text {
    margin-top: 12px;
    font-size: 13px;
}
.baht-text b { font-weight: 600; }
.doc-note { margin-top: 12px; font-size: 12px; color: #333; }
.print-bar {
    max-width: 210mm;
    margin: 0 auto 16px;
    display: flex;
    gap: 10px;
    justify-content: flex-end;
}
.print-bar button {
    font: inherit;
    padding: 8px 18px;
    border: 1.5px solid #1a1a1a;
    border-radius: 6px;
    background: #fff;
    cursor: pointer;
}
.print-bar button.primary { background: #1a1a1a; color: #fff; }
@media print {
    body { background: #fff; padding: 0; }
    .sheet { box-shadow: none; width: auto; min-height: auto; margin: 0; }
    .print-bar { display: none; }
    @page { size: A4; margin: 12mm; }
}
</style>
</head>
<body>
<div class="print-bar">
    <button type="button" onclick="window.print()">พิมพ์ / บันทึกเป็น PDF</button>
    <button type="button" class="primary" onclick="window.print()">พิมพ์</button>
</div>
<div class="sheet">
    <div class="doc-head">
        <div class="issuer">
            <?php if ($issuer['has_logo']): ?>
            <img src="<?= htmlspecialchars((string)$issuer['logo_url']) ?>" alt="โลโก้">
            <?php endif; ?>
            <h2><?= htmlspecialchars((string)($issuer['name'] ?? '')) ?></h2>
            <?php if (!empty($issuer['address'])): ?><p><?= nl2br(htmlspecialchars((string)$issuer['address'])) ?></p><?php endif; ?>
            <?php if (!empty($issuer['tax_id'])): ?><p>เลขผู้เสียภาษี: <?= htmlspecialchars((string)$issuer['tax_id']) ?><?php if (!empty($issuer['branch'])): ?> สาขา<?= htmlspecialchars((string)$issuer['branch']) ?><?php endif; ?></p><?php endif; ?>
        </div>
        <div class="doc-title">
            <h1><?= htmlspecialchars($docTypeName) ?></h1>
            <p>เลขที่ <?= htmlspecialchars($docNumber !== '' ? $docNumber : '—') ?></p>
        </div>
    </div>

    <div class="doc-meta">
        <div>
            <h3>เรียงเป็น</h3>
            <p><?= htmlspecialchars((string)($document['contact_name'] ?? '—')) ?></p>
        </div>
        <div class="num">
            <p>วันที่ <?= htmlspecialchars((string)($document['issue_date'] ?? '—')) ?></p>
            <?php if ($docType === 'invoice' && !empty($document['due_date'])): ?>
            <p>วันครบกำหนด <?= htmlspecialchars((string)$document['due_date']) ?></p>
            <?php endif; ?>
        </div>
    </div>

    <table class="items">
        <thead>
        <tr>
            <th class="c w-seq">ลำดับ</th>
            <th>รายการ</th>
            <th class="n w-qty">จำนวน</th>
            <th class="n w-price">ราคา/หน่วย</th>
            <th class="n w-disc">ส่วนลด</th>
            <th class="n w-total">จำนวนเงิน</th>
        </tr>
        </thead>
        <tbody>
        <?php foreach ($items as $index => $item): ?>
        <tr>
            <td class="c"><?= $index + 1 ?></td>
            <td><?= htmlspecialchars((string)$item['description']) ?></td>
            <td class="n"><?= htmlspecialchars((string)$item['quantity']) ?></td>
            <td class="n"><?= htmlspecialchars(number_format((float)$item['unit_price'], 2)) ?></td>
            <td class="n"><?= htmlspecialchars(number_format((float)$item['line_discount'], 2)) ?></td>
            <td class="n"><?= htmlspecialchars(number_format((float)$item['line_total'], 2)) ?></td>
        </tr>
        <?php endforeach; ?>
        </tbody>
    </table>

    <div class="totals">
        <?php if ($vatMode !== 'none'): ?>
        <p><span>รวมเงิน<?= $vatMode === 'included' ? '' : 'ก่อน VAT' ?></span><span><?= htmlspecialchars(number_format((float)$document['subtotal'], 2)) ?></span></p>
        <p><span>VAT 7%</span><span><?= htmlspecialchars(number_format((float)$document['vat'], 2)) ?></span></p>
        <?php else: ?>
        <p><span>รวมเงิน</span><span><?= htmlspecialchars(number_format((float)$document['subtotal'], 2)) ?></span></p>
        <?php endif; ?>
        <?php if ((float)$document['withholding'] > 0): ?>
        <p><span>หัก ณ ที่จ่าย <?= htmlspecialchars((string)$document['withholding_rate']) ?>%</span><span><?= htmlspecialchars(number_format((float)$document['withholding'], 2)) ?></span></p>
        <?php endif; ?>
        <p class="grand"><span>ยอดรับสุทธิ</span><span><?= htmlspecialchars(number_format((float)$document['net_total'], 2)) ?></span></p>
    </div>

    <p class="baht-text">ตัวอักษร: <b><?= htmlspecialchars($bahtTextLine) ?></b></p>
    <?php if (!empty($document['note'])): ?>
    <p class="doc-note">หมายเหตุ: <?= htmlspecialchars((string)$document['note']) ?></p>
    <?php endif; ?>
</div>
<script>
// หน้าพิมพ์เปิดมาให้พิมพ์ได้ทันทีผ่านการพิมพ์ของเบราว์เซอร์ (REQ-F10)
document.querySelector('.print-bar button.primary').addEventListener('click', () => window.print());
</script>
</body>
</html>
