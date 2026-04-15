<?php

declare(strict_types=1);

namespace SenLtd\ICalApi\Tests;

use PHPUnit\Framework\TestCase;
use SenLtd\ICalApi\ICalValidator;

final class ICalValidatorTest extends TestCase
{
    public function testValidMinimalDocumentHasNoErrors(): void
    {
        $ics = implode("\r\n", [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:-//test//EN',
            'BEGIN:VEVENT',
            'UID:abc@test',
            'DTSTAMP:20260415T120000Z',
            'DTSTART:20260420T090000Z',
            'DTEND:20260420T100000Z',
            'SUMMARY:x',
            'END:VEVENT',
            'END:VCALENDAR',
            '',
        ]);
        $errors = ICalValidator::validate($ics);
        $this->assertSame([], $errors);
    }

    public function testEmptyDocumentReportsEmptyError(): void
    {
        $errors = ICalValidator::validate('');
        $this->assertNotEmpty($errors);
        $this->assertSame('empty', $errors[0]['rule']);
    }

    public function testMissingVersionIsFlagged(): void
    {
        $ics = "BEGIN:VCALENDAR\r\nPRODID:-//t//EN\r\nEND:VCALENDAR\r\n";
        $errors = ICalValidator::validate($ics);
        $rules = array_column($errors, 'rule');
        $this->assertContains('VERSION', $rules);
    }

    public function testMissingProdidIsFlagged(): void
    {
        $ics = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nEND:VCALENDAR\r\n";
        $errors = ICalValidator::validate($ics);
        $rules = array_column($errors, 'rule');
        $this->assertContains('PRODID', $rules);
    }

    public function testMissingUidInVeventIsFlagged(): void
    {
        $ics = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:x\r\nBEGIN:VEVENT\r\nDTSTAMP:20260415T120000Z\r\nDTSTART:20260420T090000Z\r\nDTEND:20260420T100000Z\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
        $errors = ICalValidator::validate($ics);
        $rules = array_column($errors, 'rule');
        $this->assertContains('UID', $rules);
    }

    public function testMissingDtstampDtstartDtend(): void
    {
        $ics = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:x\r\nBEGIN:VEVENT\r\nUID:y\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
        $errors = ICalValidator::validate($ics);
        $rules = array_column($errors, 'rule');
        $this->assertContains('DTSTAMP', $rules);
        $this->assertContains('DTSTART', $rules);
        $this->assertContains('DTEND', $rules);
    }

    public function testInvalidDatetimeValueIsFlagged(): void
    {
        $ics = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:x\r\nBEGIN:VEVENT\r\nUID:u\r\nDTSTAMP:20260415T120000Z\r\nDTSTART:2026-04-20T09:00:00Z\r\nDTEND:20260420T100000Z\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
        $errors = ICalValidator::validate($ics);
        $rules = array_column($errors, 'rule');
        $this->assertContains('DTSTART', $rules);
    }

    public function testBareLfIsFlaggedAsCrlfWarning(): void
    {
        $ics = "BEGIN:VCALENDAR\nVERSION:2.0\nPRODID:x\nEND:VCALENDAR\n";
        $errors = ICalValidator::validate($ics);
        $rules = array_column($errors, 'rule');
        $this->assertContains('CRLF', $rules);
    }

    public function testUnterminatedVeventIsFlagged(): void
    {
        $ics = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:x\r\nBEGIN:VEVENT\r\nUID:u\r\nDTSTAMP:20260415T120000Z\r\nDTSTART:20260420T090000Z\r\nDTEND:20260420T100000Z\r\nEND:VCALENDAR\r\n";
        $errors = ICalValidator::validate($ics);
        $rules = array_column($errors, 'rule');
        $this->assertContains('VEVENT', $rules);
    }

    public function testFixturesLoadFromDisk(): void
    {
        $good = file_get_contents(__DIR__ . '/fixtures/simple.ics');
        $bad  = file_get_contents(__DIR__ . '/fixtures/bad.ics');
        $this->assertNotFalse($good);
        $this->assertNotFalse($bad);

        $this->assertSame([], ICalValidator::validate($good));
        $this->assertNotEmpty(ICalValidator::validate($bad));
    }
}
