<?php

declare(strict_types=1);

namespace SenLtd\ICalApi;

/**
 * Structural validator for iCalendar text (no full RFC 5545 grammar).
 *
 * The goal is to flag the mistakes we see in practice from hand-written
 * feeds:
 *   - missing BEGIN:VCALENDAR / END:VCALENDAR envelope
 *   - missing VERSION / PRODID
 *   - VEVENT missing UID, DTSTAMP, DTSTART, DTEND
 *   - DTSTART / DTEND / DTSTAMP with invalid basic date format
 *   - bare LF (not CRLF) — warning, not a fatal error because lots of real
 *     feeds land LF-only after being piped through `curl | cat`
 *
 * Returns a list of {line, rule, message}. An empty list means "valid".
 */
final class ICalValidator
{
    /**
     * @return list<array{line:int, rule:string, message:string}>
     */
    public static function validate(string $ical): array
    {
        $errors = [];

        // We unfold so logical lines survive multi-line properties.
        // After unfold(), each entry is one logical content line.
        $rawLines = preg_split('/\r\n|\n/', $ical) ?: [];
        if ($rawLines !== [] && end($rawLines) === '') {
            array_pop($rawLines);
        }

        // CRLF check: count raw newlines — if input had any LF without CR,
        // flag as a single warning.
        if (str_contains($ical, "\n") && !str_contains($ical, "\r\n")) {
            $errors[] = ['line' => 0, 'rule' => 'CRLF', 'message' => 'document uses LF line endings; RFC 5545 requires CRLF'];
        }

        /** @var list<array{line:int, text:string}> $logical */
        $logical = [];
        $lineNo  = 0;
        foreach ($rawLines as $ln) {
            $lineNo++;
            if ($ln !== '' && ($ln[0] === ' ' || $ln[0] === "\t")) {
                // Continuation. Append to previous logical line.
                if ($logical !== []) {
                    $logical[count($logical) - 1]['text'] .= substr($ln, 1);
                }
                continue;
            }
            $logical[] = ['line' => $lineNo, 'text' => $ln];
        }

        if ($logical === []) {
            $errors[] = ['line' => 1, 'rule' => 'empty', 'message' => 'empty document'];
            return $errors;
        }

        // Envelope check.
        if ($logical[0]['text'] !== 'BEGIN:VCALENDAR') {
            $errors[] = ['line' => $logical[0]['line'], 'rule' => 'VCALENDAR', 'message' => 'first line must be BEGIN:VCALENDAR'];
        }
        $last = $logical[count($logical) - 1];
        if ($last['text'] !== 'END:VCALENDAR') {
            $errors[] = ['line' => $last['line'], 'rule' => 'VCALENDAR', 'message' => 'last line must be END:VCALENDAR'];
        }

        // Property presence at VCALENDAR level.
        $hasVersion = false;
        $hasProdid  = false;
        foreach ($logical as $entry) {
            if (str_starts_with($entry['text'], 'VERSION:')) {
                $hasVersion = true;
            }
            if (str_starts_with($entry['text'], 'PRODID:')) {
                $hasProdid = true;
            }
        }
        if (!$hasVersion) {
            $errors[] = ['line' => 0, 'rule' => 'VERSION', 'message' => 'VERSION property is required'];
        }
        if (!$hasProdid) {
            $errors[] = ['line' => 0, 'rule' => 'PRODID', 'message' => 'PRODID property is required'];
        }

        // Walk VEVENT blocks.
        $inEvent   = false;
        $eventStart = 0;
        $seen       = [];
        foreach ($logical as $entry) {
            $text = $entry['text'];
            if ($text === 'BEGIN:VEVENT') {
                $inEvent    = true;
                $eventStart = $entry['line'];
                $seen       = [];
                continue;
            }
            if ($text === 'END:VEVENT') {
                if (!$inEvent) {
                    $errors[] = ['line' => $entry['line'], 'rule' => 'VEVENT', 'message' => 'END:VEVENT without BEGIN'];
                    continue;
                }
                foreach (['UID', 'DTSTAMP', 'DTSTART', 'DTEND'] as $req) {
                    if (!in_array($req, $seen, true)) {
                        $errors[] = ['line' => $eventStart, 'rule' => $req, 'message' => "VEVENT missing $req"];
                    }
                }
                $inEvent = false;
                continue;
            }
            if (!$inEvent) {
                continue;
            }
            // Collect property names; accept "NAME:" or "NAME;param=x:".
            if (preg_match('/^([A-Z][A-Z0-9-]*)[;:]/', $text, $m)) {
                $name     = $m[1];
                $seen[]   = $name;
                if (in_array($name, ['DTSTART', 'DTEND', 'DTSTAMP'], true)) {
                    // Value is whatever is after the first ':'.
                    $colon = strpos($text, ':');
                    if ($colon === false) {
                        $errors[] = ['line' => $entry['line'], 'rule' => $name, 'message' => "$name missing value"];
                    } else {
                        $val = substr($text, $colon + 1);
                        if (!self::looksLikeIcalDatetime($val)) {
                            $errors[] = ['line' => $entry['line'], 'rule' => $name, 'message' => "$name has invalid datetime value: $val"];
                        }
                    }
                }
            }
        }
        if ($inEvent) {
            $errors[] = ['line' => $eventStart, 'rule' => 'VEVENT', 'message' => 'unterminated VEVENT'];
        }

        return $errors;
    }

    public static function looksLikeIcalDatetime(string $v): bool
    {
        return (bool) preg_match('/^\d{8}T\d{6}Z?$/', $v);
    }
}
