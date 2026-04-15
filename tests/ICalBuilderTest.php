<?php

declare(strict_types=1);

namespace SenLtd\ICalApi\Tests;

use PHPUnit\Framework\TestCase;
use SenLtd\ICalApi\EventValidator;
use SenLtd\ICalApi\ICalBuilder;

final class ICalBuilderTest extends TestCase
{
    private function build(array $payload, int $now = 1_700_000_000): string
    {
        $validated = EventValidator::validate($payload);
        return ICalBuilder::build($validated, $now);
    }

    public function testOutputUsesCrlf(): void
    {
        $ics = $this->build([
            'calendar' => ['name' => 'Team'],
            'events'   => [['title' => 'x', 'start' => '2026-04-20T09:00:00Z', 'end' => '2026-04-20T10:00:00Z']],
        ]);
        // Every \n must be preceded by \r.
        $this->assertSame(substr_count($ics, "\n"), substr_count($ics, "\r\n"));
        // Must end with CRLF.
        $this->assertStringEndsWith("\r\n", $ics);
    }

    public function testContainsMandatoryHeaders(): void
    {
        $ics = $this->build([
            'calendar' => ['name' => 'Team'],
            'events'   => [['title' => 'x', 'start' => '2026-04-20T09:00:00Z', 'end' => '2026-04-20T10:00:00Z']],
        ]);
        $this->assertStringContainsString("BEGIN:VCALENDAR\r\n", $ics);
        $this->assertStringContainsString("VERSION:2.0\r\n", $ics);
        $this->assertStringContainsString("PRODID:", $ics);
        $this->assertStringContainsString("END:VCALENDAR\r\n", $ics);
    }

    public function testContainsEventRequiredProperties(): void
    {
        $ics = $this->build([
            'calendar' => ['name' => 'Team'],
            'events'   => [['title' => 'x', 'start' => '2026-04-20T09:00:00Z', 'end' => '2026-04-20T10:00:00Z']],
        ]);
        $this->assertStringContainsString('BEGIN:VEVENT', $ics);
        $this->assertStringContainsString('UID:', $ics);
        $this->assertStringContainsString('DTSTAMP:', $ics);
        $this->assertStringContainsString('DTSTART:20260420T090000Z', $ics);
        $this->assertStringContainsString('DTEND:20260420T100000Z', $ics);
        $this->assertStringContainsString('SUMMARY:x', $ics);
    }

    public function testDtstampIsNowInUtc(): void
    {
        $now = 1_700_000_000; // 2023-11-14T22:13:20Z
        $ics = $this->build([
            'calendar' => ['name' => 'x'],
            'events'   => [['title' => 't', 'start' => '2026-04-20T09:00:00Z', 'end' => '2026-04-20T10:00:00Z']],
        ], $now);
        $this->assertStringContainsString('DTSTAMP:20231114T221320Z', $ics);
    }

    public function testFloatingDateTimeHasNoZSuffix(): void
    {
        $ics = $this->build([
            'calendar' => ['name' => 'x'],
            'events'   => [['title' => 't', 'start' => '2026-04-20T09:00:00', 'end' => '2026-04-20T10:00:00']],
        ]);
        $this->assertStringContainsString('DTSTART:20260420T090000', $ics);
        $this->assertStringNotContainsString('DTSTART:20260420T090000Z', $ics);
    }

    public function testRrulePresentWhenRecurrenceSet(): void
    {
        $ics = $this->build([
            'calendar' => ['name' => 'x'],
            'events'   => [[
                'title' => 't',
                'start' => '2026-04-20T09:00:00Z',
                'end'   => '2026-04-20T10:00:00Z',
                'recurrence' => ['freq' => 'WEEKLY', 'interval' => 2, 'count' => 10],
            ]],
        ]);
        $this->assertStringContainsString('RRULE:FREQ=WEEKLY;INTERVAL=2;COUNT=10', $ics);
    }

    public function testEscapingRunsInSummary(): void
    {
        $ics = $this->build([
            'calendar' => ['name' => 'x'],
            'events'   => [[
                'title' => 'A, B; C\\D',
                'start' => '2026-04-20T09:00:00Z',
                'end'   => '2026-04-20T10:00:00Z',
            ]],
        ]);
        $this->assertStringContainsString('SUMMARY:A\\, B\\; C\\\\D', $ics);
    }

    public function testLongSummaryIsFoldedInOutput(): void
    {
        $title = str_repeat('X', 200);
        $ics   = $this->build([
            'calendar' => ['name' => 'x'],
            'events'   => [['title' => $title, 'start' => '2026-04-20T09:00:00Z', 'end' => '2026-04-20T10:00:00Z']],
        ]);
        // After folding, no single CRLF-delimited line exceeds 75 bytes.
        foreach (explode("\r\n", $ics) as $line) {
            $this->assertLessThanOrEqual(75, strlen($line));
        }
    }

    public function testMultipleEventsEmittedInOrder(): void
    {
        $ics = $this->build([
            'calendar' => ['name' => 'x'],
            'events'   => [
                ['title' => 'Alpha',   'start' => '2026-04-20T09:00:00Z', 'end' => '2026-04-20T10:00:00Z'],
                ['title' => 'Bravo',   'start' => '2026-04-21T09:00:00Z', 'end' => '2026-04-21T10:00:00Z'],
                ['title' => 'Charlie', 'start' => '2026-04-22T09:00:00Z', 'end' => '2026-04-22T10:00:00Z'],
            ],
        ]);
        $aPos = strpos($ics, 'SUMMARY:Alpha');
        $bPos = strpos($ics, 'SUMMARY:Bravo');
        $cPos = strpos($ics, 'SUMMARY:Charlie');
        $this->assertIsInt($aPos);
        $this->assertIsInt($bPos);
        $this->assertIsInt($cPos);
        $this->assertLessThan($bPos, $aPos);
        $this->assertLessThan($cPos, $bPos);
        $this->assertSame(3, substr_count($ics, 'BEGIN:VEVENT'));
        $this->assertSame(3, substr_count($ics, 'END:VEVENT'));
    }
}
