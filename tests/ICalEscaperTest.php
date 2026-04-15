<?php

declare(strict_types=1);

namespace SenLtd\ICalApi\Tests;

use PHPUnit\Framework\TestCase;
use SenLtd\ICalApi\ICalEscaper;

final class ICalEscaperTest extends TestCase
{
    public function testEscapesBackslashFirst(): void
    {
        // A literal backslash must become two backslashes.
        $this->assertSame('a\\\\b', ICalEscaper::text('a\\b'));
    }

    public function testEscapesSemicolon(): void
    {
        $this->assertSame('a\\;b', ICalEscaper::text('a;b'));
    }

    public function testEscapesComma(): void
    {
        $this->assertSame('a\\,b', ICalEscaper::text('a,b'));
    }

    public function testEscapesNewlineAsLiteralBackslashN(): void
    {
        // Raw "\n" input → literal "\n" output (backslash + lowercase n).
        $this->assertSame('a\\nb', ICalEscaper::text("a\nb"));
    }

    public function testNormalizesCrlfAndCrToLf(): void
    {
        $this->assertSame('a\\nb', ICalEscaper::text("a\r\nb"));
        $this->assertSame('a\\nb', ICalEscaper::text("a\rb"));
    }

    public function testEscapingOrderDoesNotDoubleEscape(): void
    {
        // "\," → we only want "\\\," not "\\\\,".
        // Input is a literal backslash followed by a comma.
        $out = ICalEscaper::text("\\,");
        // Expected: \\ + \, → four chars: \\\,
        $this->assertSame('\\\\\\,', $out);
    }

    public function testLeavesPlainAsciiAlone(): void
    {
        $this->assertSame('Hello World 123', ICalEscaper::text('Hello World 123'));
    }

    public function testUnicodePassesThrough(): void
    {
        $this->assertSame('会議室 A', ICalEscaper::text('会議室 A'));
    }
}
