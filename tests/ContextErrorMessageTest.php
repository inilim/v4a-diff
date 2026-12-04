<?php

declare(strict_types=1);

namespace Inilim\Test;

use Inilim\V4A\ApplyMode;
use Inilim\V4A\Exception\DiffSyntaxException;
use Inilim\V4A\V4A;
use Inilim\Test\Support\TempDirectoryTestCase;

final class ContextErrorMessageTest extends TempDirectoryTestCase
{
    public function testStringErrorReportsFirstMismatchingContextLineAndBytes(): void
    {
        $source = "<?php\nsecond\u{200B}\n";
        $diff = "@@\n <?php\n second";

        $exception = $this->assertThrows(
            DiffSyntaxException::class,
            static fn() => V4A::apply($source, $diff)
        );
        $message = $exception->getMessage();

        $this->assertStringStartsWith('line 1 unmatched context', $message);
        $this->assertStringContainsString('matching 2 context line(s)', $message);
        $this->assertStringContainsString(
            'first mismatching context line is 2 of 2 at source line 2 of 3',
            $message
        );
        $this->assertStringContainsString('expected "second"', $message);
        $this->assertStringContainsString('found "second\\u200b"', $message);
        $this->assertStringContainsString('first differing byte is offset 6', $message);
        $this->assertStringContainsString('7365636f6e64', $message);
        $this->assertStringContainsString('e2808b', $message);
        $this->assertStringContainsString('invisible', $message);
    }

    public function testApplyFileErrorIncludesFilePathAndOperation(): void
    {
        $path = $this->path('broken.php');
        $this->write('broken.php', "<?php\nsecond\u{200B}\n");

        $exception = $this->assertThrows(
            DiffSyntaxException::class,
            static fn() => V4A::applyFile(
                $path,
                "@@\n <?php\n second",
                ApplyMode::UPDATE
            )
        );
        $message = $exception->getMessage();

        $this->assertStringContainsString('file "' . $path . '"', $message);
        $this->assertStringContainsString('update operation', $message);
        $this->assertStringContainsString('first mismatching context line is 2 of 2', $message);
    }

    public function testMultiFileErrorIncludesFilePathAndPatchSectionLine(): void
    {
        $path = $this->path('broken.php');
        $this->write('broken.php', "<?php\nsecond\u{200B}\n");

        $patch = <<<'DIFF'
*** Begin Patch
*** Update File: broken.php
@@
 <?php
 second
*** End Patch
DIFF;

        $exception = $this->assertThrows(
            DiffSyntaxException::class,
            fn() => V4A::applyFiles($patch, $this->baseDir)
        );
        $message = $exception->getMessage();

        $this->assertStringContainsString('file "' . $path . '"', $message);
        $this->assertStringContainsString(
            'multi-file section starting at patch line 2, update operation',
            $message
        );
        $this->assertStringContainsString('first mismatching context line is 2 of 2', $message);
    }
}