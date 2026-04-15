<?php

declare(strict_types=1);

namespace SenLtd\ICalApi;

/**
 * Builds a valid RFC 5545 iCalendar document from a validated payload.
 *
 * The output is guaranteed to:
 *   - Use CRLF for every line break (RFC 5545 §3.1)
 *   - Fold content lines at 75 octets (RFC 5545 §3.1)
 *   - Escape TEXT values per §3.3.11
 *   - Contain VERSION, PRODID, UID, DTSTAMP, DTSTART, DTEND for each event
 *   - End with "END:VCALENDAR\r\n"
 *
 * We do NOT emit VTIMEZONE blocks. Events with "utc:true" get a trailing Z
 * on the UTC datetime; everything else becomes a floating datetime (no TZ
 * info). This is a deliberate simplification — see README.
 */
final class ICalBuilder
{
    public const PRODID = '-//SEN LLC//ical-api 1.0//EN';

    /**
     * @param array{calendar: array<string,mixed>, events: list<array<string,mixed>>} $payload
     */
    public static function build(array $payload, ?int $nowTs = null): string
    {
        $nowTs ??= time();
        $dtstamp = self::utcStamp($nowTs);

        $lines   = [];
        $lines[] = 'BEGIN:VCALENDAR';
        $lines[] = 'VERSION:2.0';
        $lines[] = 'PRODID:' . ICalEscaper::text(self::PRODID);
        $lines[] = 'CALSCALE:GREGORIAN';
        $lines[] = 'METHOD:PUBLISH';
        $lines[] = 'X-WR-CALNAME:' . ICalEscaper::text((string) $payload['calendar']['name']);
        if (!empty($payload['calendar']['description'])) {
            $lines[] = 'X-WR-CALDESC:' . ICalEscaper::text((string) $payload['calendar']['description']);
        }

        foreach ($payload['events'] as $ev) {
            foreach (self::buildEvent($ev, $dtstamp) as $line) {
                $lines[] = $line;
            }
        }

        $lines[] = 'END:VCALENDAR';

        $document = implode("\n", $lines) . "\n";
        return ICalFolder::foldDocument($document);
    }

    /**
     * Emit the VEVENT block for one validated event.
     *
     * @param array<string,mixed> $ev
     * @return list<string>
     */
    public static function buildEvent(array $ev, string $dtstamp): array
    {
        /** @var array{ts:int,tz:?string,utc:bool} $start */
        $start = $ev['start'];
        /** @var array{ts:int,tz:?string,utc:bool} $end */
        $end   = $ev['end'];

        $lines = [];
        $lines[] = 'BEGIN:VEVENT';
        $lines[] = 'UID:' . (string) $ev['uid'];
        $lines[] = 'DTSTAMP:' . $dtstamp;
        $lines[] = 'DTSTART' . self::datetimeSuffix($start);
        $lines[] = 'DTEND'   . self::datetimeSuffix($end);
        $lines[] = 'SUMMARY:' . ICalEscaper::text((string) $ev['title']);

        if (!empty($ev['location'])) {
            $lines[] = 'LOCATION:' . ICalEscaper::text((string) $ev['location']);
        }
        if (!empty($ev['description'])) {
            $lines[] = 'DESCRIPTION:' . ICalEscaper::text((string) $ev['description']);
        }
        if (!empty($ev['url'])) {
            // URI values are not TEXT — no escaping, but validator keeps them simple.
            $lines[] = 'URL:' . (string) $ev['url'];
        }
        if (!empty($ev['recurrence'])) {
            $lines[] = 'RRULE:' . self::rrule($ev['recurrence']);
        }

        $lines[] = 'END:VEVENT';
        return $lines;
    }

    /**
     * @param array{ts:int,tz:?string,utc:bool} $dt
     */
    private static function datetimeSuffix(array $dt): string
    {
        if ($dt['utc']) {
            return ':' . self::utcStamp($dt['ts']);
        }
        // Floating local time — no Z, no TZID param.
        return ':' . self::floatingStamp($dt['ts']);
    }

    public static function utcStamp(int $ts): string
    {
        return gmdate('Ymd\THis\Z', $ts);
    }

    public static function floatingStamp(int $ts): string
    {
        return gmdate('Ymd\THis', $ts);
    }

    /**
     * @param array{freq:string,interval:?int,count:?int,until:?int} $rec
     */
    public static function rrule(array $rec): string
    {
        $parts = ['FREQ=' . $rec['freq']];
        if ($rec['interval'] !== null) {
            $parts[] = 'INTERVAL=' . $rec['interval'];
        }
        if ($rec['count'] !== null) {
            $parts[] = 'COUNT=' . $rec['count'];
        }
        if ($rec['until'] !== null) {
            $parts[] = 'UNTIL=' . self::utcStamp($rec['until']);
        }
        return implode(';', $parts);
    }
}
