<?php

declare(strict_types=1);

namespace Inilim\Test;

use Inilim\V4A\Exception\DiffSyntaxException;
use Inilim\V4A\Parser;
use Inilim\Test\Support\V4ATestCase;

final class ParserTest extends V4ATestCase
{
    public function testNormalizeDiffLinesHandlesEmptyString(): void
    {
        $this->assertSame([], Parser::normalizeDiffLines(''));
    }

    public function testNormalizeDiffLinesHandlesSingleLine(): void
    {
        $this->assertSame(['single'], Parser::normalizeDiffLines('single'));
    }

    public function testNormalizeDiffLinesKeepsOnlyOneTrailingEmptyRemoved(): void
    {
        $this->assertSame(['aaa', ''], Parser::normalizeDiffLines("aaa\n\n"));
    }

    public function testNormalizeDiffLinesLoneCrlfYieldsSingleEmptyLine(): void
    {
        $this->assertSame([''], Parser::normalizeDiffLines("\r\n"));
    }

    public function testNormalizeDiffLinesLoneNewlineYieldsSingleEmptyLine(): void
    {
        $this->assertSame([''], Parser::normalizeDiffLines("\n"));
    }

    public function testNormalizeDiffLinesPreservesInternalEmptyLines(): void
    {
        $this->assertSame(['aaa', '', 'bbb'], Parser::normalizeDiffLines("aaa\n\nbbb"));
    }

    public function testNormalizeDiffLinesSplitsOnCrlf(): void
    {
        $this->assertSame(
            ['aaa', 'bbb', 'ccc'],
            Parser::normalizeDiffLines("aaa\r\nbbb\r\nccc")
        );
    }

    public function testNormalizeDiffLinesTrimsTrailingEmptyLine(): void
    {
        $this->assertSame(['aaa', 'bbb'], Parser::normalizeDiffLines("aaa\nbbb\n"));
    }

    public function testParseCreateDiffEmptyInputYieldsEmptyOutput(): void
    {
        $this->assertSame([], Parser::parseCreateDiff([]));
    }

    public function testParseCreateDiffParsesSingleAddLine(): void
    {
        $this->assertSame(['hello'], Parser::parseCreateDiff(['+hello']));
    }

    public function testParseCreateDiffParsesMultipleAddLines(): void
    {
        $this->assertSame(
            ['aaa', 'bbb', 'ccc'],
            Parser::parseCreateDiff(['+aaa', '+bbb', '+ccc'])
        );
    }

    public function testParseCreateDiffPreservesEmptyLineContent(): void
    {
        $this->assertSame(
            ['line1', '', 'line3'],
            Parser::parseCreateDiff(['+line1', '+', '+line3'])
        );
    }

    public function testParseCreateDiffThrowsOnDeletePrefix(): void
    {
        $this->assertThrows(
            DiffSyntaxException::class,
            static fn() => Parser::parseCreateDiff(['+ok', '-bad']),
            "expected '+' prefix"
        );
    }

    public function testParseCreateDiffThrowsOnMissingPlusPrefix(): void
    {
        $this->assertThrows(
            DiffSyntaxException::class,
            static fn() => Parser::parseCreateDiff(['+ok', ' bad']),
            "expected '+' prefix"
        );
    }

    public function testParseCreateDiffErrorIncludesLineNumber(): void
    {
        $this->assertThrows(
            DiffSyntaxException::class,
            static fn() => Parser::parseCreateDiff(['+ok', '+fine', '-bad']),
            'line 3'
        );
    }

    public function testParseCreateDiffErrorHasNoColonAfterLineNumber(): void
    {
        $exception = $this->assertThrows(
            DiffSyntaxException::class,
            static fn() => Parser::parseCreateDiff(['+ok', '-bad'])
        );

        $this->assertStringContainsString('line 2 ', $exception->getMessage());
        $this->assertStringNotContainsString('line 2:', $exception->getMessage());
    }

    public function testParseUpdateDiffBareAddOnlySectionAnchorsChunkAtContextStart(): void
    {
        $parsed = Parser::parseUpdateDiff(['@@', '+x'], "a\nb");

        $this->assertCount(1, $parsed->diffChunks);
        $this->assertSame(0, $parsed->diffChunks[0]->sourceIndex);
        $this->assertSame([], $parsed->diffChunks[0]->deletedLines);
        $this->assertSame(['x'], $parsed->diffChunks[0]->insertedLines);
    }

    public function testParseUpdateDiffEofFallbackToEarlierMatchAddsHeavyFuzz(): void
    {
        $parsed = Parser::parseUpdateDiff(
            ['@@', '-target', '+T', '*** End of File'],
            "target\nafter\nmore"
        );

        $this->assertCount(1, $parsed->diffChunks);
        $this->assertSame(0, $parsed->diffChunks[0]->sourceIndex);
        $this->assertSame(10000, $parsed->fuzzScore);
    }

    public function testParseUpdateDiffTreatsConsecutiveAnchorsAsStack(): void
    {
        $parsed = Parser::parseUpdateDiff(
            ['@@ a', '@@ b', '-b', '+B'],
            "a\nb"
        );

        $this->assertCount(1, $parsed->diffChunks);
        $this->assertSame(1, $parsed->diffChunks[0]->sourceIndex);
        $this->assertSame(['b'], $parsed->diffChunks[0]->deletedLines);
        $this->assertSame(['B'], $parsed->diffChunks[0]->insertedLines);
    }

    public function testParseUpdateDiffHandlesEofMarker(): void
    {
        $parsed = Parser::parseUpdateDiff(
            ['@@ bbb', ' bbb', '-ccc', '+CCC', '*** End of File'],
            "aaa\nbbb\nccc"
        );

        $this->assertCount(1, $parsed->diffChunks);
        $this->assertSame(['CCC'], $parsed->diffChunks[0]->insertedLines);
    }

    public function testParseUpdateDiffHandlesAdjacentDeleteAddTransitions(): void
    {
        $parsed = Parser::parseUpdateDiff(
            ['@@', ' aaa', '-bbb', '+BBB', '-ccc', '+CCC', ' ddd'],
            "aaa\nbbb\nccc\nddd"
        );

        $this->assertCount(1, $parsed->diffChunks);
        $this->assertSame(['bbb', 'ccc'], $parsed->diffChunks[0]->deletedLines);
        $this->assertSame(['BBB', 'CCC'], $parsed->diffChunks[0]->insertedLines);
    }

    public function testParseUpdateDiffHandlesEmptyLineAsContext(): void
    {
        $parsed = Parser::parseUpdateDiff(
            ['@@', ' aaa', '', '-bbb', '+BBB'],
            "aaa\n\nbbb"
        );

        $this->assertCount(1, $parsed->diffChunks);
        $this->assertSame(['bbb'], $parsed->diffChunks[0]->deletedLines);
    }

    public function testParseUpdateDiffHandlesPureDeleteChunk(): void
    {
        $parsed = Parser::parseUpdateDiff(
            ['@@', ' aaa', '-bbb', ' ccc'],
            "aaa\nbbb\nccc"
        );

        $this->assertCount(1, $parsed->diffChunks);
        $this->assertSame(1, $parsed->diffChunks[0]->sourceIndex);
        $this->assertSame(['bbb'], $parsed->diffChunks[0]->deletedLines);
        $this->assertSame([], $parsed->diffChunks[0]->insertedLines);
    }

    public function testParseUpdateDiffHandlesPureInsertChunk(): void
    {
        $parsed = Parser::parseUpdateDiff(
            ['@@', ' aaa', '+new', ' bbb'],
            "aaa\nbbb"
        );

        $this->assertCount(1, $parsed->diffChunks);
        $this->assertSame(1, $parsed->diffChunks[0]->sourceIndex);
        $this->assertSame([], $parsed->diffChunks[0]->deletedLines);
        $this->assertSame(['new'], $parsed->diffChunks[0]->insertedLines);
    }

    public function testParseUpdateDiffParsesAnchorHunk(): void
    {
        $parsed = Parser::parseUpdateDiff(
            ['@@ bbb', ' bbb', '-ccc', '+CCC'],
            "aaa\nbbb\nccc"
        );

        $this->assertCount(1, $parsed->diffChunks);
        $this->assertSame(2, $parsed->diffChunks[0]->sourceIndex);
    }

    public function testParseUpdateDiffParsesBareHunk(): void
    {
        $parsed = Parser::parseUpdateDiff(
            ['@@', ' aaa', '-bbb', '+BBB', ' ccc'],
            "aaa\nbbb\nccc"
        );

        $this->assertCount(1, $parsed->diffChunks);
        $this->assertSame(1, $parsed->diffChunks[0]->sourceIndex);
        $this->assertSame(['bbb'], $parsed->diffChunks[0]->deletedLines);
        $this->assertSame(['BBB'], $parsed->diffChunks[0]->insertedLines);
    }

    public function testParseUpdateDiffParsesMultiHunkDiff(): void
    {
        $parsed = Parser::parseUpdateDiff(
            [
                '@@',
                ' aaa',
                '-bbb',
                '+BBB',
                ' ccc',
                '@@ eee',
                ' eee',
                '-fff',
                '+FFF',
            ],
            "aaa\nbbb\nccc\nddd\neee\nfff"
        );

        $this->assertCount(2, $parsed->diffChunks);
        $this->assertSame(['bbb'], $parsed->diffChunks[0]->deletedLines);
        $this->assertSame(['fff'], $parsed->diffChunks[1]->deletedLines);
    }

    public function testParseUpdateDiffThrowsOnUnmatchedContext(): void
    {
        $this->assertThrows(
            DiffSyntaxException::class,
            static fn() => Parser::parseUpdateDiff(
                ['@@', ' zzz', '-bbb', '+BBB'],
                "aaa\nbbb"
            ),
            'unmatched context'
        );
    }

    public function testParseUpdateDiffUnexpectedLineErrorCarriesLineNumberAndContent(): void
    {
        $exception = $this->assertThrows(
            DiffSyntaxException::class,
            static fn() => Parser::parseUpdateDiff(
                ['@@', ' a', '-b', '+B', '***', ' c'],
                "a\nb\nc"
            )
        );

        $this->assertStringStartsWith('line ', $exception->getMessage());
        $this->assertStringContainsString('unexpected line "***"', $exception->getMessage());
        $this->assertStringNotContainsString('unexpected line prefix', $exception->getMessage());
    }

    public function testParseUpdateDiffUnexpectedPrefixErrorIncludesLineNumber(): void
    {
        $exception = $this->assertThrows(
            DiffSyntaxException::class,
            static fn() => Parser::parseUpdateDiff(
                ['@@', ' aaa', 'Xbad'],
                "aaa\nbbb"
            )
        );

        $this->assertStringStartsWith('line ', $exception->getMessage());
        $this->assertStringContainsString('unexpected line prefix', $exception->getMessage());
    }

    public function testParseUpdateDiffUnmatchedContextErrorIncludesLineNumber(): void
    {
        $exception = $this->assertThrows(
            DiffSyntaxException::class,
            static fn() => Parser::parseUpdateDiff(
                ['@@', ' zzz', '-bbb', '+BBB'],
                "aaa\nbbb"
            )
        );

        $this->assertStringStartsWith('line ', $exception->getMessage());
    }

    public function testParseUpdateDiffUnmatchedContextErrorIncludesSourceLine(): void
    {
        $this->assertThrows(
            DiffSyntaxException::class,
            static fn() => Parser::parseUpdateDiff(
                ['@@', ' zzz', '-bbb', '+BBB'],
                "aaa\nbbb"
            ),
            'source line'
        );
    }

    public function testParseUpdateDiffFuzzScoreNonzeroForWhitespaceMatch(): void
    {
        $parsed = Parser::parseUpdateDiff(
            ['@@', ' aaa', '-bbb', '+BBB'],
            "aaa\nbbb  "
        );

        $this->assertGreaterThan(0, $parsed->fuzzScore);
    }

    public function testParseUpdateDiffFuzzScoreZeroForExactMatch(): void
    {
        $parsed = Parser::parseUpdateDiff(
            ['@@', ' aaa', '-bbb', '+BBB'],
            "aaa\nbbb"
        );

        $this->assertSame(0, $parsed->fuzzScore);
    }
}