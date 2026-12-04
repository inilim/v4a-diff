<?php

declare(strict_types=1);

namespace Inilim\Test;

use Inilim\V4A\Exception\DiffSyntaxException;
use Inilim\V4A\V4A;
use Inilim\Test\Support\TempDirectoryTestCase;

final class ExtractFilesTest extends TempDirectoryTestCase
{
    public function testExtractsUniqueResolvedPathsWithoutTouchingFilesystem(): void
    {
        $this->write('existing.txt', 'existing');

        $patch = <<<'DIFF'
*** Begin Patch
*** Add File: added/nested.txt
+new
*** Update File: existing.txt
@@
-existing
+updated
*** Delete File: deleted.txt
*** Update File: legacy.txt
*** Move to: moved.txt
@@
-old
+new
*** Update File: existing.txt
@@
-updated
+updated again
*** End Patch
DIFF;

        $files = V4A::extractFiles($patch, $this->baseDir);

        $this->assertSame(
            [
                $this->path('added/nested.txt'),
                $this->path('existing.txt'),
                $this->path('deleted.txt'),
                $this->path('legacy.txt'),
                $this->path('moved.txt'),
            ],
            $files
        );

        $this->assertSame('existing', \file_get_contents($this->path('existing.txt')));
        $this->assertFalse(\file_exists($this->path('added')));
        $this->assertFalse(\file_exists($this->path('deleted.txt')));
        $this->assertFalse(\file_exists($this->path('legacy.txt')));
        $this->assertFalse(\file_exists($this->path('moved.txt')));
    }

    public function testExtractionDoesNotRequireBasePathOrTargetsToExist(): void
    {
        $basePath = $this->path('missing-base');
        $patch = <<<'DIFF'
*** Update File: src/existing.php
@@
-old
+new
*** Add File: src/created.php
+created
*** Update File: src/legacy.php
*** Move to: src/modern.php
DIFF;

        $files = V4A::extractFiles($patch, $basePath);

        $this->assertSame(
            [
                $basePath . \DIRECTORY_SEPARATOR . 'src/existing.php',
                $basePath . \DIRECTORY_SEPARATOR . 'src/created.php',
                $basePath . \DIRECTORY_SEPARATOR . 'src/legacy.php',
                $basePath . \DIRECTORY_SEPARATOR . 'src/modern.php',
            ],
            $files
        );
        $this->assertFalse(\file_exists($basePath));
    }

    public function testDefaultBasePathLeavesRelativePathsUnchanged(): void
    {
        $patch = <<<'DIFF'
*** Update File: src/File.php
@@
-old
+new
DIFF;

        $this->assertSame(['src/File.php'], V4A::extractFiles($patch));
    }

    public function testAbsolutePathsArePreserved(): void
    {
        $absolutePath = $this->path('absolute.txt');
        $patch = "*** Add File: {$absolutePath}\n+content";

        $this->assertSame(
            [$absolutePath],
            V4A::extractFiles($patch, $this->baseDir)
        );
    }

    public function testMoveToSamePathIsReturnedOnce(): void
    {
        $path = $this->path('same.txt');
        $patch = "*** Update File: {$path}\n*** Move to: {$path}\n@@\n-a\n+b";

        $this->assertSame(
            [$path],
            V4A::extractFiles($patch, $this->baseDir)
        );
    }

    public function testEmptyPatchReturnsEmptyList(): void
    {
        $this->assertSame([], V4A::extractFiles('', $this->baseDir));
    }

    public function testInvalidHeaderThrowsDiffSyntaxException(): void
    {
        $this->assertThrows(
            DiffSyntaxException::class,
            fn() => V4A::extractFiles("@@\n-old\n+new", $this->baseDir),
            'expected a file header'
        );
    }

    public function testMissingMoveTargetThrowsDiffSyntaxException(): void
    {
        $patch = <<<'DIFF'
*** Update File: any.txt
*** Move to:
@@
-a
+b
DIFF;

        $this->assertThrows(
            DiffSyntaxException::class,
            fn() => V4A::extractFiles($patch, $this->baseDir),
            'move target path is missing'
        );
    }
}