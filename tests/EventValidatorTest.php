<?php

declare(strict_types=1);

namespace SenLtd\ICalApi\Tests;

use PHPUnit\Framework\TestCase;
use SenLtd\ICalApi\EventValidator;
use SenLtd\ICalApi\ValidationError;

final class EventValidatorTest extends TestCase
{
    public function testHappyPathMinimalPayload(): void
    {
        $out = EventValidator::validate([
            'calendar' => ['name' => 'Team'],
            'events'   => [['title' => 'Hi', 'start' => '2026-04-20T09:00:00Z', 'end' => '2026-04-20T10:00:00Z']],
        ]);
        $this->assertSame('Team', $out['calendar']['name']);
        $this->assertCount(1, $out['events']);
        $this->assertSame('Hi', $out['events'][0]['title']);
        $this->assertTrue($out['events'][0]['start']['utc']);
    }

    public function testEndBeforeStartIs422(): void
    {
        $this->expectException(ValidationError::class);
        $this->expectExceptionMessageMatches('/strictly after/');
        EventValidator::validate([
            'calendar' => ['name' => 'x'],
            'events'   => [['title' => 'bad', 'start' => '2026-04-20T10:00:00Z', 'end' => '2026-04-20T09:00:00Z']],
        ]);
    }

    public function testEndEqualsStartIsRejected(): void
    {
        $this->expectException(ValidationError::class);
        EventValidator::validate([
            'calendar' => ['name' => 'x'],
            'events'   => [['title' => 't', 'start' => '2026-04-20T09:00:00Z', 'end' => '2026-04-20T09:00:00Z']],
        ]);
    }

    public function testMissingCalendarThrows(): void
    {
        $this->expectException(ValidationError::class);
        EventValidator::validate(['events' => [['title' => 'x', 'start' => '2026-04-20T09:00:00Z', 'end' => '2026-04-20T10:00:00Z']]]);
    }

    public function testEmptyEventsArrayIsRejected(): void
    {
        $this->expectException(ValidationError::class);
        EventValidator::validate(['calendar' => ['name' => 'x'], 'events' => []]);
    }

    public function testUidGeneratedWhenMissing(): void
    {
        $out = EventValidator::validate([
            'calendar' => ['name' => 'x'],
            'events'   => [['title' => 't', 'start' => '2026-04-20T09:00:00Z', 'end' => '2026-04-20T10:00:00Z']],
        ]);
        $this->assertNotEmpty($out['events'][0]['uid']);
        $this->assertStringContainsString('@ical-api', $out['events'][0]['uid']);
    }

    public function testUidPreservedWhenProvided(): void
    {
        $out = EventValidator::validate([
            'calendar' => ['name' => 'x'],
            'events'   => [[
                'uid'   => 'my-stable-id-123@example.com',
                'title' => 't',
                'start' => '2026-04-20T09:00:00Z',
                'end'   => '2026-04-20T10:00:00Z',
            ]],
        ]);
        $this->assertSame('my-stable-id-123@example.com', $out['events'][0]['uid']);
    }

    public function testAcceptsBasicIcalFormat(): void
    {
        $out = EventValidator::validate([
            'calendar' => ['name' => 'x'],
            'events'   => [[
                'title' => 't',
                'start' => '20260420T090000Z',
                'end'   => '20260420T100000Z',
            ]],
        ]);
        $this->assertTrue($out['events'][0]['start']['utc']);
    }

    public function testAcceptsFloatingIsoWithoutTz(): void
    {
        $out = EventValidator::validate([
            'calendar' => ['name' => 'x'],
            'events'   => [[
                'title' => 't',
                'start' => '2026-04-20T09:00:00',
                'end'   => '2026-04-20T10:00:00',
            ]],
        ]);
        $this->assertFalse($out['events'][0]['start']['utc']);
    }

    public function testRejectsGarbageDatetime(): void
    {
        $this->expectException(ValidationError::class);
        EventValidator::validate([
            'calendar' => ['name' => 'x'],
            'events'   => [['title' => 't', 'start' => 'not-a-date', 'end' => '2026-04-20T10:00:00Z']],
        ]);
    }

    public function testRecurrenceSimpleDaily(): void
    {
        $out = EventValidator::validate([
            'calendar' => ['name' => 'x'],
            'events'   => [[
                'title' => 't',
                'start' => '2026-04-20T09:00:00Z',
                'end'   => '2026-04-20T10:00:00Z',
                'recurrence' => ['freq' => 'DAILY', 'interval' => 1, 'count' => 5],
            ]],
        ]);
        $this->assertSame('DAILY', $out['events'][0]['recurrence']['freq']);
        $this->assertSame(5, $out['events'][0]['recurrence']['count']);
    }

    public function testRecurrenceRejectsUnknownFreq(): void
    {
        $this->expectException(ValidationError::class);
        EventValidator::validate([
            'calendar' => ['name' => 'x'],
            'events'   => [[
                'title' => 't',
                'start' => '2026-04-20T09:00:00Z',
                'end'   => '2026-04-20T10:00:00Z',
                'recurrence' => ['freq' => 'HOURLY'],
            ]],
        ]);
    }

    public function testRecurrenceCountAndUntilAreMutex(): void
    {
        $this->expectException(ValidationError::class);
        EventValidator::validate([
            'calendar' => ['name' => 'x'],
            'events'   => [[
                'title' => 't',
                'start' => '2026-04-20T09:00:00Z',
                'end'   => '2026-04-20T10:00:00Z',
                'recurrence' => ['freq' => 'WEEKLY', 'count' => 5, 'until' => '2026-12-31T00:00:00Z'],
            ]],
        ]);
    }

    public function testBadTimezoneIsRejected(): void
    {
        $this->expectException(ValidationError::class);
        EventValidator::validate([
            'calendar' => ['name' => 'x', 'timezone' => 'Not/AZone'],
            'events'   => [['title' => 't', 'start' => '2026-04-20T09:00:00Z', 'end' => '2026-04-20T10:00:00Z']],
        ]);
    }
}
