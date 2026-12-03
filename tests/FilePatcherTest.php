<?php

declare(strict_types=1);

namespace Inilim\Test;

use Inilim\V4A\ApplyMode;
use Inilim\V4A\Exception\FileOperationException;
use Inilim\V4A\V4A;
use Inilim\Test\Support\V4ATestCase;

final class FilePatcherTest extends V4ATestCase
{
    private string $baseDir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->baseDir = \sys_get_temp_dir() . '/v4a-diff-' . \bin2hex(\random_bytes(8));
        $this->assertTrue(\mkdir($this->baseDir, 0777, true));
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->baseDir);

        parent::tearDown();
    }

    public function testCreateWritesNewFile(): void
    {
        $path = $this->path('created.txt');

        $result = V4A::applyFile($path, "+hello\n+world", ApplyMode::CREATE);

        $this->assertTrue(\is_file($path));
        $this->assertSame("hello\nworld", \file_get_contents($path));
        $this->assertSame($path, $result->sourcePath);
        $this->assertSame($path, $result->targetPath);
        $this->assertTrue($result->written);
        $this->assertFalse($result->deleted);
        $this->assertSame("hello\nworld", $result->result->text);
        $this->assertSame('', $result->result->source);
    }

    public function testCreateThrowsIfFileExists(): void
    {
        $path = $this->path('exists.txt');
        \file_put_contents($path, 'existing');

        $this->assertThrows(
            FileOperationException::class,
            static fn() => V4A::applyFile($path, '+new', ApplyMode::CREATE),
            'file already exists'
        );

        $this->assertSame('existing', \file_get_contents($path));
    }

    public function testCreateThrowsWhenDirectoryIsMissing(): void
    {
        $path = $this->baseDir . '/missing/file.txt';

        $this->assertThrows(
            FileOperationException::class,
            static fn() => V4A::applyFile($path, '+new', ApplyMode::CREATE),
            'directory does not exist'
        );

        $this->assertFalse(\file_exists($path));
    }

    public function testUpdateWritesChangedFile(): void
    {
        $path = $this->path('update.txt');
        \file_put_contents($path, 'const x = 1');

        $result = V4A::applyFile(
            $path,
            "@@\n-const x = 1\n+const x = 2",
            ApplyMode::UPDATE
        );

        $this->assertSame('const x = 2', \file_get_contents($path));
        $this->assertTrue($result->written);
        $this->assertFalse($result->deleted);
        $this->assertSame($path, $result->sourcePath);
        $this->assertSame($path, $result->targetPath);
    }

    public function testUpdateSkipsWriteWhenUnchanged(): void
    {
        $path = $this->path('same.txt');
        \file_put_contents($path, 'same');

        $result = V4A::applyFile($path, '', ApplyMode::UPDATE);

        $this->assertSame('same', \file_get_contents($path));
        $this->assertFalse($result->written);
        $this->assertFalse($result->deleted);
        $this->assertSame('same', $result->result->text);
    }

    public function testDeleteRemovesFile(): void
    {
        $path = $this->path('delete.txt');
        \file_put_contents($path, "old\nfile");

        $result = V4A::applyFile($path, '', ApplyMode::DELETE);

        $this->assertFalse(\file_exists($path));
        $this->assertTrue($result->deleted);
        $this->assertFalse($result->written);
        $this->assertNull($result->targetPath);
        $this->assertSame($path, $result->sourcePath);
        $this->assertSame('', $result->result->text);
        $this->assertSame("old\nfile", $result->result->source);
    }

    public function testMoveWithExplicitTargetPath(): void
    {
        $sourcePath = $this->path('source.txt');
        $targetPath = $this->path('target.txt');
        \file_put_contents($sourcePath, "a\nb");

        $result = V4A::applyFile(
            $sourcePath,
            "@@\n a\n-b\n+B",
            ApplyMode::MOVE,
            $targetPath
        );

        $this->assertFalse(\file_exists($sourcePath));
        $this->assertTrue(\is_file($targetPath));
        $this->assertSame("a\nB", \file_get_contents($targetPath));
        $this->assertSame($sourcePath, $result->sourcePath);
        $this->assertSame($targetPath, $result->targetPath);
        $this->assertTrue($result->written);
        $this->assertFalse($result->deleted);
    }

    public function testMoveReadsTargetFromDiff(): void
    {
        $sourcePath = $this->path('source-with-target.txt');
        $targetPath = $this->path('target-from-diff.txt');
        \file_put_contents($sourcePath, "a\nb");

        $diff = "*** Move to: {$targetPath}\n@@\n a\n-b\n+B";

        $result = V4A::applyFile($sourcePath, $diff, ApplyMode::MOVE);

        $this->assertFalse(\file_exists($sourcePath));
        $this->assertTrue(\is_file($targetPath));
        $this->assertSame("a\nB", \file_get_contents($targetPath));
        $this->assertSame($targetPath, $result->targetPath);
    }

    public function testMoveThrowsIfTargetExists(): void
    {
        $sourcePath = $this->path('source-existing-target.txt');
        $targetPath = $this->path('existing-target.txt');
        \file_put_contents($sourcePath, 'a');
        \file_put_contents($targetPath, 'existing');

        $this->assertThrows(
            FileOperationException::class,
            static fn() => V4A::applyFile(
                $sourcePath,
                "@@\n-a\n+b",
                ApplyMode::MOVE,
                $targetPath
            ),
            'target file already exists'
        );

        $this->assertSame('a', \file_get_contents($sourcePath));
        $this->assertSame('existing', \file_get_contents($targetPath));
    }

    public function testMoveToSamePathWritesChanges(): void
    {
        $path = $this->path('same-move.txt');
        \file_put_contents($path, 'a');

        $result = V4A::applyFile($path, "@@\n-a\n+b", ApplyMode::MOVE, $path);

        $this->assertTrue(\is_file($path));
        $this->assertSame('b', \file_get_contents($path));
        $this->assertSame($path, $result->sourcePath);
        $this->assertSame($path, $result->targetPath);
        $this->assertTrue($result->written);
    }

    public function testDeleteThrowsWhenFileDoesNotExist(): void
    {
        $path = $this->path('missing-delete.txt');

        $this->assertThrows(
            FileOperationException::class,
            static fn() => V4A::applyFile($path, '', ApplyMode::DELETE),
            'file does not exist'
        );
    }

    private function path(string $name): string
    {
        return $this->baseDir . DIRECTORY_SEPARATOR . $name;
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

            $path = $directory . DIRECTORY_SEPARATOR . $item;

            if (\is_dir($path)) {
                $this->removeDirectory($path);
                continue;
            }

            @\unlink($path);
        }

        @\rmdir($directory);
    }
}