<?php
// =====================================================
// tests/unit/reminder_days_test.php — core/ReminderDays.php
// =====================================================

declare(strict_types=1);

require_once ROOT . '/core/ReminderDays.php';

test('normalize keeps only known days, sorted and unique', function (): void {
    assertSame('1,7', ReminderDays::normalize(['7', '1', '9']), 'unknown days are dropped');
    assertSame('1', ReminderDays::normalize('5,abc,1,1'), 'garbage is dropped and duplicates collapse');
    assertSame('0,3', ReminderDays::normalize('3, 0, 3'), 'spaces are trimmed');
    assertSame('0,1,7', ReminderDays::normalize([1, 7, 0, '1']), 'mixed int and strings work');
});

test('normalize returns an empty string when nothing is left', function (): void {
    assertSame('', ReminderDays::normalize([]));
    assertSame('', ReminderDays::normalize(''));
    assertSame('', ReminderDays::normalize('abc,5,-1'));
    assertSame('', ReminderDays::normalize(null));
});

test('parse turns a CSV into sorted integers', function (): void {
    assertSame([], ReminderDays::parse(''));
    assertSame([0, 1], ReminderDays::parse('0,1'));
    assertSame([1, 7], ReminderDays::parse('7,1,9'), 'parse uses normalize too');
    assertSame([3], ReminderDays::parse('3,3,3'));
});

test('label names each lead in Thai', function (): void {
    assertSame('วันนี้', ReminderDays::label(0));
    assertSame('พรุ่งนี้', ReminderDays::label(1));
    assertSame('อีก 3 วัน', ReminderDays::label(3));
    assertSame('อีก 7 วัน', ReminderDays::label(7));
});

test('fromAlertDays keeps the largest choice that fits the old number', function (): void {
    assertSame('7', ReminderDays::fromAlertDays(14), '14 days becomes 7');
    assertSame('7', ReminderDays::fromAlertDays(7));
    assertSame('3', ReminderDays::fromAlertDays(5), '5 days becomes 3');
    assertSame('3', ReminderDays::fromAlertDays(3));
    assertSame('1', ReminderDays::fromAlertDays(2), '2 days becomes 1');
    assertSame('1', ReminderDays::fromAlertDays(1));
    assertSame('0', ReminderDays::fromAlertDays(0), 'same day stays same day');
    assertSame('0', ReminderDays::fromAlertDays(-1), 'a negative old value still lands on a known choice');
});
