<?php

declare(strict_types=1);

namespace Inilim\Test;

use Inilim\V4A\ApplyMode;
use Inilim\V4A\Exception\DiffSyntaxException;
use Inilim\V4A\Exception\FileOperationException;
use Inilim\V4A\V4A;
use Inilim\Test\Support\V4ATestCase;

final class DryRunTest extends V4ATestCase
{
    private string $baseDir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->baseDir = \sys_get_temp_dir() . '/v4a-dry-run-' . \bin2hex(\random_bytes(8));
        $this->assertTrue(\mkdir($this->baseDir, 0777, true));
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->baseDir);

        parent::tearDown();
    }

    public function testPreviewFileUpdateDoesNotWriteAndReturnsResult(): void
    {
        $path = $this->path('update.txt');
        $this->write('update.txt', "old\nkeep");

        $result = V4A::previewFile($path, "@@\n-old\n+new\n keep");

        $this->assertTrue($result->dryRun);
        $this->assertSame("new\nkeep", $result->result->text);
        $this->assertSame("old\nkeep", \file_get_contents($path));
        $this->assertTrue($result->written);
        $this->assertFalse($result->deleted);
        $this->assertSame($path, $result->sourcePath);
        $this->assertSame($path, $result->targetPath);
    }

    public function testApplyFileDryRunParameterDoesNotWrite(): void
    {
        $path = $this->path('parameter.txt');
        $this->write('parameter.txt', 'a');

        $result = V4A::applyFile(
            $path,
            "@@\n-a\n+b",
            ApplyMode::UPDATE,
            null,
            true
        );

        $this->assertTrue($result->dryRun);
        $this->assertSame('b', $result->result->text);
        $this->assertSame('a', \file_get_contents($path));
        $this->assertTrue($result->written);
        $this->assertFalse($result->deleted);
    }

    public function testPreviewCreateDoesNotCreateFile(): void
    {
        $path = $this->path('created.txt');

        $result = V4A::previewFile($path, "+hello\n+world", ApplyMode::CREATE);

        $this->assertFalse(\file_exists($path));
        $this->assertSame("hello\nworld", $result->result->text);
        $this->assertTrue($result->written);
        $this->assertFalse($result->deleted);
        $this->assertTrue($result->dryRun);
        $this->assertSame($path, $result->sourcePath);
        $this->assertSame($path, $result->targetPath);
    }

    public function testPreviewDeleteDoesNotRemoveFile(): void
    {
        $path = $this->path('delete.txt');
        $this->write('delete.txt', "old\nfile");

        $result = V4A::previewFile($path, '', ApplyMode::DELETE);

        $this->assertTrue(\file_exists($path));
        $this->assertSame("old\nfile", \file_get_contents($path));
        $this->assertSame('', $result->result->text);
        $this->assertFalse($result->written);
        $this->assertTrue($result->deleted);
        $this->assertTrue($result->dryRun);
        $this->assertNull($result->targetPath);
    }

    public function testPreviewMoveDoesNotWriteOrDelete(): void
    {
        $sourcePath = $this->path('move-source.txt');
        $targetPath = $this->path('move-target.txt');
        $this->write('move-source.txt', "a\nb");

        $result = V4A::previewFile(
            $sourcePath,
            "@@\n a\n-b\n+B",
            ApplyMode::MOVE,
            $targetPath
        );

        $this->assertTrue(\file_exists($sourcePath));
        $this->assertSame("a\nb", \file_get_contents($sourcePath));
        $this->assertFalse(\file_exists($targetPath));
        $this->assertSame("a\nB", $result->result->text);
        $this->assertSame($sourcePath, $result->sourcePath);
        $this->assertSame($targetPath, $result->targetPath);
        $this->assertTrue($result->written);
        $this->assertFalse($result->deleted);
        $this->assertTrue($result->dryRun);
    }

    public function testPreviewStillValidatesSourceAndTargetState(): void
    {
        $existingPath = $this->path('exists.txt');
        $this->write('exists.txt', 'existing');

        $this->assertThrows(
            FileOperationException::class,
            fn() => V4A::previewFile($existingPath, '+new', ApplyMode::CREATE),
            'file already exists'
        );

        $this->assertThrows(
            FileOperationException::class,
            fn() => V4A::previewFile($this->path('missing.txt'), '', ApplyMode::UPDATE),
            'file does not exist'
        );

        $this->write('match.txt', 'a');

        $this->assertThrows(
            DiffSyntaxException::class,
            fn() => V4A::previewFile(
                $this->path('match.txt'),
                "@@\n-missing\n+replacement"
            ),
            'unmatched context'
        );

        $this->assertSame('existing', \file_get_contents($existingPath));
        $this->assertSame('a', \file_get_contents($this->path('match.txt')));
    }

    public function testPreviewFilesAppliesWholePatchInMemoryOnly(): void
    {
        $this->write('update.txt', 'old');
        $this->write('delete.txt', 'bye');
        $this->write('move.txt', 'move');

        $patch = <<<'DIFF'
*** Update File: update.txt
@@
-old
+new
*** Add File: nested/deep/added.txt
+hello
*** Delete File: delete.txt
*** Update File: move.txt
*** Move to: moved.txt
@@
-move
+changed
DIFF;

        $result = V4A::previewFiles($patch, $this->baseDir);

        $this->assertTrue($result->dryRun);
        $this->assertCount(4, $result->files);

        $this->assertSame('old', \file_get_contents($this->path('update.txt')));
        $this->assertSame('bye', \file_get_contents($this->path('delete.txt')));
        $this->assertSame('move', \file_get_contents($this->path('move.txt')));
        $this->assertFalse(\file_exists($this->path('nested/deep/added.txt')));
        $this->assertFalse(\file_exists($this->path('moved.txt')));
        $this->assertFalse(\is_dir($this->path('nested')));

        $this->assertSame('new', $result->files[0]->result->text);
        $this->assertTrue($result->files[0]->written);
        $this->assertTrue($result->files[0]->dryRun);

        $this->assertSame('hello', $result->files[1]->result->text);
        $this->assertSame(
            $this->path('nested/deep/added.txt'),
            $result->files[1]->sourcePath
        );
        $this->assertTrue($result->files[1]->written);
        $this->assertTrue($result->files[1]->dryRun);

        $this->assertTrue($result->files[2]->deleted);
        $this->assertFalse($result->files[2]->written);
        $this->assertTrue($result->files[2]->dryRun);

        $this->assertSame('changed', $result->files[3]->result->text);
        $this->assertSame($this->path('moved.txt'), $result->files[3]->targetPath);
        $this->assertTrue($result->files[3]->written);
        $this->assertTrue($result->files[3]->dryRun);

        $array = $result->toArray();

        $this->assertTrue($array['dryRun']);
        $this->assertTrue($array['files'][0]['dryRun']);
        $this->assertTrue($array['files'][1]['dryRun']);
        $this->assertTrue($array['files'][2]['dryRun']);
        $this->assertTrue($array['files'][3]['dryRun']);
    }

    public function testApplyFilesDryRunParameterDoesNotCommit(): void
    {
        $this->write('a.txt', 'a');

        $patch = <<<'DIFF'
*** Update File: a.txt
@@
-a
+b
DIFF;

        $result = V4A::applyFiles($patch, $this->baseDir, true);

        $this->assertSame('a', \file_get_contents($this->path('a.txt')));
        $this->assertTrue($result->dryRun);
        $this->assertSame('b', $result->files[0]->result->text);
        $this->assertTrue($result->files[0]->written);
        $this->assertTrue($result->files[0]->dryRun);
    }

    public function testPreviewAliasesDoNotWrite(): void
    {
        $patch = "*** Add File: alias.txt\n+alias";

        $previewPatch = V4A::previewPatch($patch, $this->baseDir);
        $previewMultiFile = V4A::previewMultiFile($patch, $this->baseDir);

        $this->assertFalse(\file_exists($this->path('alias.txt')));
        $this->assertTrue($previewPatch->dryRun);
        $this->assertTrue($previewMultiFile->dryRun);
        $this->assertSame('alias', $previewPatch->files[0]->result->text);
        $this->assertSame('alias', $previewMultiFile->files[0]->result->text);
    }

    public function testPreviewDoesNotBlockSubsequentRealApply(): void
    {
        $path = $this->path('flow.txt');
        $this->write('flow.txt', 'old');

        $preview = V4A::previewFile($path, "@@\n-old\n+new");

        $this->assertTrue($preview->dryRun);
        $this->assertSame('old', \file_get_contents($path));

        $applied = V4A::applyFile($path, "@@\n-old\n+new");

        $this->assertFalse($applied->dryRun);
        $this->assertTrue($applied->written);
        $this->assertSame('new', \file_get_contents($path));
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