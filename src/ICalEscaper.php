<?php

declare(strict_types=1);

namespace SenLtd\ICalApi;

/**
 * RFC 5545 §3.3.11 TEXT escaping.
 *
 * In a TEXT value, these characters carry meaning and must be escaped:
 *   backslash  \   →   \\
 *   newline    \n  →   \n (literal backslash + n)
 *   comma      ,   →   \,
 *   semicolon  ;   →   \;
 *
 * The order matters: backslash MUST be escaped first, otherwise you double-
 * escape the backslashes introduced by escaping the other characters.
 *
 * CR is normalized to LF before replacement — consumers do not want to see
 * bare CRs in a TEXT value and the spec does not define them.
 */
final class ICalEscaper
{
    public static function text(string $value): string
    {
        // Normalize CRLF / CR to LF first so we only deal with one newline form.
        $value = str_replace(["\r\n", "\r"], "\n", $value);

        // Order matters: escape backslashes first.
        $value = str_replace('\\', '\\\\', $value);
        $value = str_replace(';', '\\;', $value);
        $value = str_replace(',', '\\,', $value);
        $value = str_replace("\n", '\\n', $value);

        return $value;
    }
}
