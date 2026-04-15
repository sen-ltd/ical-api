<?php

declare(strict_types=1);

namespace SenLtd\ICalApi\Tests;

use PHPUnit\Framework\TestCase;
use SenLtd\ICalApi\ICalFolder;

final class ICalFolderTest extends TestCase
{
    public function testShortLineIsUnchanged(): void
    {
        $this->assertSame('BEGIN:VCALENDAR', ICalFolder::foldLine('BEGIN:VCALENDAR'));
    }

    public function testExactly75BytesIsNotFolded(): void
    {
        $line = str_repeat('A', 75);
        $this->assertSame($line, ICalFolder::foldLine($line));
    }

    public function test76BytesIsFoldedAtByte75(): void
    {
        $line   = str_repeat('A', 76);
        $folded = ICalFolder::foldLine($line);
        $lines  = explode("\r\n", $folded);
        $this->assertCount(2, $lines);
        $this->assertSame(75, strlen($lines[0]));
        $this->assertSame(' A', $lines[1]); // leading SPACE + 1 char
    }

    public function testLongAsciiLineIsFoldedRepeatedly(): void
    {
        $line   = str_repeat('X', 200);
        $folded = ICalFolder::foldLine($line);
        $lines  = explode("\r\n", $folded);
        // First: 75. Subsequent each consume 74 content bytes (+leading SPACE).
        $this->assertSame(75, strlen($lines[0]));
        foreach (array_slice($lines, 1) as $cont) {
            $this->assertSame(' ', $cont[0]);
            $this->assertLessThanOrEqual(75, strlen($cont));
        }
        // Reassembling with the continuation-stripping rule yields the original.
        $rebuilt = $lines[0];
        foreach (array_slice($lines, 1) as $cont) {
            $rebuilt .= substr($cont, 1);
        }
        $this->assertSame($line, $rebuilt);
    }

    public function testFoldUsesCrlfNotLf(): void
    {
        $line   = str_repeat('A', 100);
        $folded = ICalFolder::foldLine($line);
        $this->assertStringContainsString("\r\n", $folded);
        // And no bare LF (every LF should be preceded by CR).
        $this->assertSame(substr_count($folded, "\n"), substr_count($folded, "\r\n"));
    }

    public function testMultiByteCharactersAreNotSplitMidCodepoint(): void
    {
        // 40 Japanese characters × 3 bytes = 120 bytes.
        $line   = str_repeat('あ', 40);
        $folded = ICalFolder::foldLine($line);
        $segments = explode("\r\n", $folded);

        // Each segment (minus the leading SPACE on continuations) must be
        // valid UTF-8 — if we split inside あ (E3 81 82), mb_check_encoding
        // would fail.
        foreach ($segments as $i => $seg) {
            $content = $i === 0 ? $seg : substr($seg, 1);
            $this->assertTrue(mb_check_encoding($content, 'UTF-8'), "segment $i is not valid UTF-8");
        }

        // First segment must be ≤ 75 bytes.
        $this->assertLessThanOrEqual(75, strlen($segments[0]));
    }

    public function testFoldDocumentJoinsWithCrlfAndEndsWithCrlf(): void
    {
        $doc    = "BEGIN:VCALENDAR\nVERSION:2.0\nEND:VCALENDAR\n";
        $folded = ICalFolder::foldDocument($doc);
        $this->assertStringEndsWith("\r\n", $folded);
        $this->assertStringContainsString("BEGIN:VCALENDAR\r\n", $folded);
        $this->assertStringContainsString("VERSION:2.0\r\n", $folded);
        $this->assertStringContainsString("END:VCALENDAR\r\n", $folded);
    }

    public function testFoldDocumentDoesNotContainBareLfOrBareCr(): void
    {
        $doc    = "BEGIN:VCALENDAR\nVERSION:2.0\nEND:VCALENDAR\n";
        $folded = ICalFolder::foldDocument($doc);
        // All LFs must be CRLF.
        $this->assertSame(substr_count($folded, "\n"), substr_count($folded, "\r\n"));
        // No bare CRs.
        $this->assertSame(substr_count($folded, "\r"), substr_count($folded, "\r\n"));
    }
}
