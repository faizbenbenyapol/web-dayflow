<?php
// =====================================================
// tests/unit/project_document_test.php — ยอดเป็นตัวอักษรไทย (REQ-F6)
// กฎ "เอ็ด": หน่วย 1 ที่ไม่ได้อยู่หน้าสุดของการอ่าน เช่น สิบเอ็ดล้าน
// (ผู้ตรวจอิสระ P3 ข้อ 7: 11,000,000 อ่าน "สิบหนึ่งล้าน" ผิดไทยมาตรฐาน)
// =====================================================

declare(strict_types=1);

require_once ROOT . '/models/ProjectDocument.php';

test('baht text reads every notable case the standard Thai way', function (): void {
    $cases = [
        '0.00'        => 'ศูนย์บาทถ้วน',
        '1.00'        => 'หนึ่งบาทถ้วน',
        '11.00'       => 'สิบเอ็ดบาทถ้วน',
        '21.00'       => 'ยี่สิบเอ็ดบาทถ้วน',
        '111.00'      => 'หนึ่งร้อยสิบเอ็ดบาทถ้วน',
        '1001.00'     => 'หนึ่งพันเอ็ดบาทถ้วน',
        '1505.25'     => 'หนึ่งพันห้าร้อยห้าบาทยี่สิบห้าสตางค์',
        '1000000.00'  => 'หนึ่งล้านบาทถ้วน',
        '1000001.00'  => 'หนึ่งล้านเอ็ดบาทถ้วน',
        '11000000.00' => 'สิบเอ็ดล้านบาทถ้วน',
        '21000000.00' => 'ยี่สิบเอ็ดล้านบาทถ้วน',
        '11000001.00' => 'สิบเอ็ดล้านเอ็ดบาทถ้วน',
        '10000000.00' => 'สิบล้านบาทถ้วน',
    ];
    foreach ($cases as $amount => $expected) {
        assertSame($expected, ProjectDocument::bahtText($amount), 'bahtText(' . $amount . ')');
    }
});

test('satang-only amounts keep the baht wording rules', function (): void {
    assertSame('ยี่สิบห้าสตางค์', ProjectDocument::bahtText('0.25'));
    assertSame('หนึ่งบาทหนึ่งสตางค์', ProjectDocument::bahtText('1.01'));
});
