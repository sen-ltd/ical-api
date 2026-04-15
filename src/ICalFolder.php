<?php

declare(strict_types=1);

namespace SenLtd\ICalApi;

/**
 * RFC 5545 §3.1 line folding.
 *
 * "Lines of text SHOULD NOT be longer than 75 OCTETS, excluding the line
 * break. Long content lines SHOULD be split into a multiple line
 * representations using a line 'folding' technique. That is, a long line can
 * be split between any two characters by inserting a CRLF immediately
 * followed by a single linear white-space character (i.e., SPACE or HTAB)."
 *
 * The critical trap: 75 *octets*, not characters. With multi-byte UTF-8
 * (e.g. Japanese), naive per-character splitting breaks the spec and some
 * strict parsers. We also must not split *inside* a multi-byte sequence,
 * because the resulting half-byte run is no longer valid UTF-8.
 *
 * Algorithm: walk each logical content line as a byte string. Emit at most
 * 75 bytes to the first output segment; 74 bytes to subsequent segments
 * (the leading SPACE consumes one octet of the continuation's budget). When
 * the next byte would overflow the budget, back up to the start of the
 * current UTF-8 codepoint, emit a CRLF + SPACE, and continue.
 */
final class ICalFolder
{
    private const MAX_FIRST = 75;
    private const MAX_CONT  = 74; // 75 minus the leading SPACE

    /**
     * Fold one already-assembled content line (no embedded CRLFs).
     */
    public static function foldLine(string $line): string
    {
        $len = strlen($line);
        if ($len <= self::MAX_FIRST) {
            return $line;
        }

        $out       = '';
        $pos       = 0;
        $first     = true;

        while ($pos < $len) {
            $budget = $first ? self::MAX_FIRST : self::MAX_CONT;
            $end    = min($len, $pos + $budget);

            // If we sliced into the middle of a UTF-8 continuation byte
            // (10xxxxxx), walk back to the leading byte of that codepoint.
            // Also back off past the codepoint so it stays intact in the
            // next segment.
            if ($end < $len) {
                while ($end > $pos && (ord($line[$end]) & 0xC0) === 0x80) {
                    $end--;
                }
            }

            // Safety: if somehow we made no progress (pathological 1-byte
            // budget on a multi-byte char — shouldn't happen with budgets
            // 74/75), bail out by taking at least one byte. The lone
            // multi-byte sequence would then be emitted across segments,
            // which is invalid — but the alternative is an infinite loop.
            if ($end === $pos) {
                $end = $pos + 1;
            }

            $chunk = substr($line, $pos, $end - $pos);
            $out  .= ($first ? '' : "\r\n ") . $chunk;
            $pos   = $end;
            $first = false;
        }

        return $out;
    }

    /**
     * Fold a full iCal document: every logical content line is folded
     * independently, then they are joined with CRLF.
     *
     * The input must be a newline-delimited string (LF or CRLF). Empty
     * trailing line is dropped.
     */
    public static function foldDocument(string $document): string
    {
        $lines = preg_split('/\r\n|\n/', $document) ?: [];
        // Drop a single trailing empty string from a terminating newline.
        if ($lines !== [] && end($lines) === '') {
            array_pop($lines);
        }

        $folded = array_map(static fn(string $l): string => self::foldLine($l), $lines);
        return implode("\r\n", $folded) . "\r\n";
    }
}
