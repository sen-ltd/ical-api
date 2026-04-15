<?php

declare(strict_types=1);

namespace SenLtd\ICalApi;

/**
 * Validates + normalizes the JSON payload into a typed shape the builder
 * can consume without re-checking anything.
 *
 * This is deliberately *not* a free-form schema validator — it knows exactly
 * the ical shape we accept and produces errors that map 1:1 to fields.
 *
 * Output shape:
 *   [
 *     'calendar' => ['name' => string, 'description' => string|null, 'timezone' => string|null],
 *     'events'   => list<array{
 *         uid: string,
 *         title: string,
 *         start: array{ts:int, tz:?string, utc:bool},
 *         end:   array{ts:int, tz:?string, utc:bool},
 *         location: ?string,
 *         description: ?string,
 *         url: ?string,
 *         recurrence: ?array{freq:string, interval:?int, count:?int, until:?int}
 *     }>
 *   ]
 *
 * Errors are thrown as ValidationError with a field path + message.
 */
final class EventValidator
{
    /**
     * @param array<string,mixed> $payload
     * @return array{calendar: array<string,mixed>, events: list<array<string,mixed>>}
     */
    public static function validate(array $payload): array
    {
        if (!isset($payload['calendar']) || !is_array($payload['calendar'])) {
            throw new ValidationError('calendar', 'calendar object is required');
        }
        if (!isset($payload['events']) || !is_array($payload['events'])) {
            throw new ValidationError('events', 'events array is required');
        }

        $cal = self::validateCalendar($payload['calendar']);

        /** @var list<array<string,mixed>> $events */
        $events = [];
        foreach ($payload['events'] as $i => $raw) {
            if (!is_array($raw)) {
                throw new ValidationError("events[$i]", 'event must be an object');
            }
            $events[] = self::validateEvent($raw, (int) $i);
        }

        if ($events === []) {
            throw new ValidationError('events', 'at least one event is required');
        }

        return ['calendar' => $cal, 'events' => $events];
    }

    /**
     * @param array<string,mixed> $cal
     * @return array{name:string, description:?string, timezone:?string}
     */
    private static function validateCalendar(array $cal): array
    {
        $name = $cal['name'] ?? null;
        if (!is_string($name) || $name === '') {
            throw new ValidationError('calendar.name', 'non-empty string required');
        }
        $desc = $cal['description'] ?? null;
        if ($desc !== null && !is_string($desc)) {
            throw new ValidationError('calendar.description', 'must be a string');
        }
        $tz = $cal['timezone'] ?? null;
        if ($tz !== null && (!is_string($tz) || !self::isKnownTimezone($tz))) {
            throw new ValidationError('calendar.timezone', 'must be a valid IANA timezone');
        }
        return [
            'name'        => $name,
            'description' => $desc,
            'timezone'    => $tz,
        ];
    }

    /**
     * @param array<string,mixed> $ev
     * @return array<string,mixed>
     */
    private static function validateEvent(array $ev, int $idx): array
    {
        $title = $ev['title'] ?? null;
        if (!is_string($title) || $title === '') {
            throw new ValidationError("events[$idx].title", 'non-empty string required');
        }

        $startRaw = $ev['start'] ?? null;
        if (!is_string($startRaw)) {
            throw new ValidationError("events[$idx].start", 'ISO 8601 string required');
        }
        $endRaw = $ev['end'] ?? null;
        if (!is_string($endRaw)) {
            throw new ValidationError("events[$idx].end", 'ISO 8601 string required');
        }

        $start = self::parseDateTime($startRaw, "events[$idx].start");
        $end   = self::parseDateTime($endRaw,   "events[$idx].end");

        if ($end['ts'] <= $start['ts']) {
            throw new ValidationError("events[$idx].end", 'end must be strictly after start');
        }

        $uid = $ev['uid'] ?? null;
        if ($uid !== null && !is_string($uid)) {
            throw new ValidationError("events[$idx].uid", 'must be a string');
        }
        if ($uid === null || $uid === '') {
            $uid = self::generateUid();
        }

        $location = $ev['location']    ?? null;
        $desc     = $ev['description'] ?? null;
        $url      = $ev['url']         ?? null;

        foreach (['location' => $location, 'description' => $desc, 'url' => $url] as $k => $v) {
            if ($v !== null && !is_string($v)) {
                throw new ValidationError("events[$idx].$k", 'must be a string');
            }
        }

        $rec = null;
        if (isset($ev['recurrence'])) {
            if (!is_array($ev['recurrence'])) {
                throw new ValidationError("events[$idx].recurrence", 'must be an object');
            }
            $rec = self::validateRecurrence($ev['recurrence'], $idx);
        }

        return [
            'uid'         => $uid,
            'title'       => $title,
            'start'       => $start,
            'end'         => $end,
            'location'    => $location,
            'description' => $desc,
            'url'         => $url,
            'recurrence'  => $rec,
        ];
    }

    /**
     * Accept ISO 8601 ("2026-04-20T10:00:00Z", with or without offset) or
     * the basic iCal form "YYYYMMDDTHHMMSS[Z]".
     *
     * @return array{ts:int, tz:?string, utc:bool}
     */
    public static function parseDateTime(string $s, string $field): array
    {
        $s = trim($s);
        if ($s === '') {
            throw new ValidationError($field, 'empty datetime');
        }

        // Basic iCal form: 20260420T090000 or 20260420T090000Z
        if (preg_match('/^(\d{4})(\d{2})(\d{2})T(\d{2})(\d{2})(\d{2})(Z)?$/', $s, $m)) {
            $iso = sprintf('%s-%s-%sT%s:%s:%s%s', $m[1], $m[2], $m[3], $m[4], $m[5], $m[6], ($m[7] ?? '') === 'Z' ? 'Z' : '');
            try {
                $dt = new \DateTimeImmutable($iso, new \DateTimeZone(($m[7] ?? '') === 'Z' ? 'UTC' : 'UTC'));
            } catch (\Exception $e) {
                throw new ValidationError($field, 'invalid basic datetime: ' . $s);
            }
            return ['ts' => $dt->getTimestamp(), 'tz' => null, 'utc' => ($m[7] ?? '') === 'Z'];
        }

        // ISO 8601 — anything PHP's parser accepts.
        try {
            $dt = new \DateTimeImmutable($s);
        } catch (\Exception $e) {
            throw new ValidationError($field, 'invalid ISO 8601 datetime: ' . $s);
        }

        // "Z" or explicit +00:00 → UTC; otherwise floating (no TZ suffix emitted).
        $utc = preg_match('/(Z|[+-]\d{2}:?\d{2})$/', $s) === 1
            && ($dt->getOffset() === 0 || str_ends_with($s, 'Z'));

        return [
            'ts'  => $dt->getTimestamp(),
            'tz'  => null,
            'utc' => $utc,
        ];
    }

    /**
     * @param array<string,mixed> $rec
     * @return array{freq:string, interval:?int, count:?int, until:?int}
     */
    private static function validateRecurrence(array $rec, int $idx): array
    {
        $freq = $rec['freq'] ?? null;
        if (!is_string($freq)) {
            throw new ValidationError("events[$idx].recurrence.freq", 'string required');
        }
        $freq = strtoupper($freq);
        if (!in_array($freq, ['DAILY', 'WEEKLY', 'MONTHLY'], true)) {
            throw new ValidationError("events[$idx].recurrence.freq", 'must be DAILY, WEEKLY, or MONTHLY');
        }

        $interval = null;
        if (isset($rec['interval'])) {
            if (!is_int($rec['interval']) || $rec['interval'] < 1) {
                throw new ValidationError("events[$idx].recurrence.interval", 'positive integer required');
            }
            $interval = $rec['interval'];
        }

        $count = null;
        if (isset($rec['count'])) {
            if (!is_int($rec['count']) || $rec['count'] < 1) {
                throw new ValidationError("events[$idx].recurrence.count", 'positive integer required');
            }
            $count = $rec['count'];
        }

        $until = null;
        if (isset($rec['until'])) {
            if (!is_string($rec['until'])) {
                throw new ValidationError("events[$idx].recurrence.until", 'string required');
            }
            $parsed = self::parseDateTime($rec['until'], "events[$idx].recurrence.until");
            $until  = $parsed['ts'];
        }

        if ($count !== null && $until !== null) {
            throw new ValidationError("events[$idx].recurrence", 'count and until are mutually exclusive');
        }

        return ['freq' => $freq, 'interval' => $interval, 'count' => $count, 'until' => $until];
    }

    public static function generateUid(): string
    {
        return sprintf(
            '%s-%s@ical-api',
            bin2hex(random_bytes(8)),
            (string) time()
        );
    }

    private static function isKnownTimezone(string $tz): bool
    {
        try {
            new \DateTimeZone($tz);
            return true;
        } catch (\Exception $e) {
            return false;
        }
    }
}
