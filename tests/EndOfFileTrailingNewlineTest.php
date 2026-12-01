<?php

declare(strict_types=1);

namespace Inilim\Test;

use Inilim\V4A\Matcher;
use Inilim\V4A\V4A;
use Inilim\Test\Support\V4ATestCase;

final class EndOfFileTrailingNewlineTest extends V4ATestCase
{
    public function testFindContextEofIgnoresTrailingEmptyLineSentinel(): void
    {
        $sourceLines = [
            'function a() {',
            '  return 1;',
            '}',
            '',
            'function b() {',
            '  return 1;',
            '}',
            '',
        ];

        $match = Matcher::findContext(
            $sourceLines,
            ['  return 1;', '}'],
            0,
            true
        );

        $this->assertSame(5, $match->matchedIndex);
        $this->assertSame(0, $match->fuzzScore);
    }

    public function testEndOfFileHunkMatchesLastOccurrenceWhenSourceEndsWithNewline(): void
    {
        $source = "function a() {\n  return 1;\n}\n\nfunction b() {\n  return 1;\n}\n";
        $patch = "@@\n-  return 1;\n-}\n+  return 2;\n+}\n*** End of File";

        $result = V4A::apply($source, $patch);

        $this->assertSame(
            "function a() {\n  return 1;\n}\n\nfunction b() {\n  return 2;\n}\n",
            $result->text
        );
    }

    public function testEndOfFileHunkMatchesLastOccurrenceWithoutTrailingNewline(): void
    {
        $source = "function a() {\n  return 1;\n}\n\nfunction b() {\n  return 1;\n}";
        $patch = "@@\n-  return 1;\n-}\n+  return 2;\n+}\n*** End of File";

        $result = V4A::apply($source, $patch);

        $this->assertSame(
            "function a() {\n  return 1;\n}\n\nfunction b() {\n  return 2;\n}",
            $result->text
        );
    }

    public function testEndOfFileInsertionKeepsTrailingNewline(): void
    {
        $result = V4A::apply("a\n", "@@\n+b\n*** End of File");

        $this->assertSame("a\nb\n", $result->text);
    }
}