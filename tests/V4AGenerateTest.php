<?php

declare(strict_types=1);

namespace Inilim\Test;

use Inilim\V4A\Exception\FileOperationException;
use Inilim\V4A\V4A;
use Inilim\Test\Support\TempDirectoryTestCase;

final class V4AGenerateTest extends TempDirectoryTestCase
{
    public function testGenerateReturnsEmptyStringForIdenticalTexts(): void
    {
        $this->assertSame('', V4A::generate('same', 'same'));
        $this->assertSame('', V4A::generate('', ''));
        $this->assertSame('', V4A::generate(null, null));
    }

    public function testGenerateTreatsNullSourceAsEmptyString(): void
    {
        $this->assertSame(
            V4A::generate('', 'hello'),
            V4A::generate(null, 'hello')
        );
    }

    public function testGenerateTreatsNullTargetAsEmptyString(): void
    {
        $this->assertSame(
            V4A::generate('hello', ''),
            V4A::generate('hello', null)
        );
    }

    public function testGenerateStringAliasMatchesGenerate(): void
    {
        $source = "aaa\nbbb\nccc";
        $target = "aaa\nBBB\nccc";

        $this->assertSame(
            V4A::generate($source, $target),
            V4A::generateString($source, $target)
        );
    }

    public function testGeneratesReplacementPatchForSingleLine(): void
    {
        $patch = V4A::generate("aaa\nbbb\nccc", "aaa\nBBB\nccc");

        $this->assertSame("@@\n aaa\n-bbb\n+BBB\n ccc", $patch);
    }

    public function testGeneratesInsertionPatchForAddedLine(): void
    {
        $patch = V4A::generate("aaa\nccc", "aaa\nbbb\nccc");

        $this->assertSame("@@\n aaa\n+bbb\n ccc", $patch);
    }

    public function testGeneratesDeletionPatchForRemovedLine(): void
    {
        $patch = V4A::generate("aaa\nbbb\nccc", "aaa\nccc");

        $this->assertSame("@@\n aaa\n-bbb\n ccc", $patch);
    }

    public function testGeneratesMultipleHunksWithZeroContext(): void
    {
        $source = "a\nb\nc\nd\ne\nf\ng\nh\ni";
        $target = "a\nB\nc\nd\ne\nf\ng\nH\ni";

        $patch = V4A::generate($source, $target, 0);

        $this->assertSame("@@\n-b\n+B\n@@\n-h\n+H", $patch);
    }

    public function testGenerateUsesContextLinesToMergeHunks(): void
    {
        $source = "a\nb\nc\nd\ne\nf\ng\nh\ni";
        $target = "a\nB\nc\nd\ne\nf\ng\nH\ni";

        $patch = V4A::generate($source, $target, 1);

        $this->assertSame(
            "@@\n a\n-b\n+B\n c\n@@\n g\n-h\n+H\n i",
            $patch
        );
    }

    public function testGenerateLargeContextMergesChangesIntoSingleHunk(): void
    {
        $patch = V4A::generate("a\nb\nc\nd\ne", "a\nB\nc\nd\nE", 10);

        $this->assertSame(
            "@@\n a\n-b\n+B\n c\n d\n-e\n+E",
            $patch
        );
    }

    public function testNegativeContextLinesBehavesLikeZero(): void
    {
        $patch = V4A::generate("a\nb\nc", "a\nB\nc", -5);

        $this->assertSame("@@\n-b\n+B", $patch);
    }

    public function testPureInsertionAtStartKeepsAnchorWithZeroContext(): void
    {
        $patch = V4A::generate("b\nc", "a\nb\nc", 0);

        $this->assertSame("@@\n+a\n b", $patch);
    }

    public function testPureInsertionAtEndKeepsAnchorWithZeroContext(): void
    {
        $patch = V4A::generate("a\nb", "a\nb\nc", 0);

        $this->assertSame("@@\n b\n+c", $patch);
    }

    public function testGenerateFromEmptySource(): void
    {
        $patch = V4A::generate('', 'hello');

        $this->assertSame("@@\n-\n+hello", $patch);
        $this->assertSame('hello', V4A::apply('', $patch)->text);
    }

    public function testGenerateToEmptyTarget(): void
    {
        $patch = V4A::generate('hello', '');

        $this->assertSame("@@\n-hello\n+", $patch);
        $this->assertSame('', V4A::apply('hello', $patch)->text);
    }

    public function testGeneratePreservesTrailingNewlineThroughPatch(): void
    {
        $patch = V4A::generate("a\nb\n", "a\nB\n");

        $this->assertSame("@@\n a\n-b\n+B\n\x20", $patch);
        $this->assertSame("a\nB\n", V4A::apply("a\nb\n", $patch)->text);
    }

    public function testGenerateNormalizesCrlfNewlines(): void
    {
        $patch = V4A::generate("a\r\nb\r\n", "a\r\nB\r\n");

        $this->assertStringNotContainsString("\r", $patch);
        $this->assertSame("a\nB\n", V4A::apply("a\r\nb\r\n", $patch)->text);
    }

    public function testGeneratedPatchRoundTripsComplexMultiHunkText(): void
    {
        $source = "a\nb\nc\nd\ne\nf\ng\nh\ni";
        $target = "a\nB\nc\nd\ne\nf\ng\nH\ni";
        $patch = V4A::generate($source, $target, 0);

        $this->assertSame($target, V4A::apply($source, $patch)->text);
    }

    public function testGenerateFileUsesSourcePathInHeaderByDefault(): void
    {
        $sourcePath = $this->path('source.txt');
        $targetPath = $this->path('target.txt');
        \file_put_contents($sourcePath, "aaa\nbbb");
        \file_put_contents($targetPath, "aaa\nBBB");

        $patch = V4A::generateFile($sourcePath, $targetPath);

        $this->assertSame(
            "*** Update File: {$sourcePath}\n@@\n aaa\n-bbb\n+BBB",
            $patch
        );
    }

    public function testGenerateFileUsesProvidedFilePathInHeader(): void
    {
        $sourcePath = $this->path('source-custom.txt');
        $targetPath = $this->path('target-custom.txt');
        \file_put_contents($sourcePath, "aaa\nbbb");
        \file_put_contents($targetPath, "aaa\nBBB");

        $patch = V4A::generateFile($sourcePath, $targetPath, 'src/Example.php');

        $this->assertSame(
            "*** Update File: src/Example.php\n@@\n aaa\n-bbb\n+BBB",
            $patch
        );
    }

    public function testGenerateFileEmptyFilePathFallsBackToSourcePath(): void
    {
        $sourcePath = $this->path('source-empty-path.txt');
        $targetPath = $this->path('target-empty-path.txt');
        \file_put_contents($sourcePath, "aaa\nbbb");
        \file_put_contents($targetPath, "aaa\nBBB");

        $patch = V4A::generateFile($sourcePath, $targetPath, '');

        $this->assertStringStartsWith("*** Update File: {$sourcePath}\n", $patch);
    }

    public function testGenerateFilePatchCanBeAppliedToSourceFile(): void
    {
        $sourcePath = $this->path('apply-source.txt');
        $targetPath = $this->path('apply-target.txt');
        \file_put_contents($sourcePath, "aaa\nbbb");
        \file_put_contents($targetPath, "aaa\nBBB");

        $patch = V4A::generateFile($sourcePath, $targetPath, 'src/Example.php');
        $result = V4A::applyFile($sourcePath, $patch);

        $this->assertTrue($result->written);
        $this->assertSame("aaa\nBBB", \file_get_contents($sourcePath));
    }

    public function testGenerateFileReturnsEmptyStringWhenContentsMatch(): void
    {
        $sourcePath = $this->path('same-source.txt');
        $targetPath = $this->path('same-target.txt');
        \file_put_contents($sourcePath, "same\ncontent");
        \file_put_contents($targetPath, "same\ncontent");

        $this->assertSame('', V4A::generateFile($sourcePath, $targetPath));
    }

    public function testGenerateFileThrowsWhenSourceMissing(): void
    {
        $sourcePath = $this->path('missing-source.txt');
        $targetPath = $this->path('existing-target.txt');
        \file_put_contents($targetPath, 'target');

        $this->assertThrows(
            FileOperationException::class,
            static fn() => V4A::generateFile($sourcePath, $targetPath),
            'file does not exist'
        );
    }

    public function testGenerateFileThrowsWhenTargetMissing(): void
    {
        $sourcePath = $this->path('existing-source.txt');
        $targetPath = $this->path('missing-target.txt');
        \file_put_contents($sourcePath, 'source');

        $this->assertThrows(
            FileOperationException::class,
            static fn() => V4A::generateFile($sourcePath, $targetPath),
            'file does not exist'
        );
    }
}