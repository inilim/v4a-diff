<?php

declare(strict_types=1);

namespace Inilim\Test;

use Inilim\V4A\ApplyMode;
use Inilim\V4A\Exception\DiffSyntaxException;
use Inilim\V4A\V4A;
use Inilim\Test\Support\V4ATestCase;

final class ContextErrorMessageTest extends V4ATestCase
{
    private string $baseDir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->baseDir = \sys_get_temp_dir() . '/v4a-error-message-' . \bin2hex(\random_bytes(8));
        $this->assertTrue(\mkdir($this->baseDir, 0777, true));
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->baseDir);

        parent::tearDown();
    }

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

    private function path(string $relativePath): string
    {
        return $this->baseDir . \DIRECTORY_SEPARATOR . $relativePath;
    }

    private function write(string $relativePath, string $content): void
    {
        $path = $this->path($relativePath);
        $directory = \dirname($path);

        if (!\is_dir($directory)) {
            $this->assertTrue(\mkdir($directory, 0777, true));
        }

        $this->assertNotFalse(\file_put_contents($path, $content));
    }

    private function removeDirectory(string $directory): void
    {
        if (!\is_dir($directory)) {
            return;
        }

        $items = \scandir($directory);

        if (false === $items) {
            return;
        }

        foreach ($items as $item) {
            if ('.' === $item || '..' === $item) {
                continue;
            }

            $path = $directory . \DIRECTORY_SEPARATOR . $item;

            if (\is_dir($path)) {
                $this->removeDirectory($path);
                continue;
            }

            @\unlink($path);
        }

        @\rmdir($directory);
    }
}