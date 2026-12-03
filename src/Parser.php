<?php

declare(strict_types=1);

namespace Inilim\V4A;

use Inilim\V4A\Exception\DiffSyntaxException;
use Inilim\V4A\Internal\Text;
use Inilim\V4A\Types\DiffChunk;
use Inilim\V4A\Types\ParsedUpdate;
use Inilim\V4A\Types\ParserState;
use Inilim\V4A\Types\SectionResult;

/**
 * V4A diff format parser.
 * @internal
 */
final class Parser
{
    private const END_FILE = '*** End of File';
    private const MODE_KEEP = 'keep';
    private const PREFIX_TO_MODE = [
        '+' => DiffLineType::ADD,
        '-' => DiffLineType::DELETE,
        ' ' => self::MODE_KEEP,
    ];
    private const TERMINATORS = [
        '*** End Patch',
        '*** Update File:',
        '*** Delete File:',
        '*** Add File:',
        '*** Move to:',
    ];

    private function __construct()
    {
    }

    /**
     * @return list<string>
     */
    public static function normalizeDiffLines(string $diffText): array
    {
        $lines = \preg_split('/\r?\n/', $diffText);

        if (false === $lines) {
            return [];
        }

        if ([] !== $lines && '' === $lines[\count($lines) - 1]) {
            \array_pop($lines);
        }

        return \array_values($lines);
    }

    /**
     * @param list<string> $diffLines
     * @return list<string>
     */
    public static function parseCreateDiff(array $diffLines): array
    {
        $state = self::createState($diffLines);
        $outputLines = [];

        while (!self::isDone($state, false)) {
            $currentLine = $state->lines[$state->currentIndex] ?? '';
            $state->currentIndex += 1;

            if (!\str_starts_with($currentLine, '+')) {
                throw new DiffSyntaxException(
                    \sprintf(
                        "line %d expected '+' prefix in create mode but got \"%s\"; every content line must start with '+' (use a single '+' for an empty line)",
                        $state->currentIndex,
                        $currentLine
                    )
                );
            }

            $outputLines[] = \substr($currentLine, 1);
        }

        return $outputLines;
    }

    /**
     * @param list<string> $diffLines
     */
    public static function parseUpdateDiff(array $diffLines, string $sourceText): ParsedUpdate
    {
        $state = self::createState($diffLines);
        $sourceLines = \explode("\n", $sourceText);
        $diffChunks = [];
        $sourceOffset = 0;

        while (!self::isDone($state, true)) {
            [$anchors, $anchorCount] = self::readAnchors($state);

            if (0 === $anchorCount && 0 !== $sourceOffset) {
                throw new DiffSyntaxException(
                    \sprintf(
                        'line %d unexpected line "%s" after source line %d; expected an anchor ("@@") or the end of the patch',
                        $state->currentIndex + 1,
                        $state->lines[$state->currentIndex] ?? '',
                        $sourceOffset + 1
                    )
                );
            }

            $requireAnchorMatch = $anchorCount > 1;
            $checkAmbiguity = $anchorCount <= 1;
            $anchorCursor = $sourceOffset;
            $contextStart = $sourceOffset;

            foreach ($anchors as $anchorIndex => $anchorText) {
                $resolution = Matcher::resolveAnchorMatch(
                    $anchorText,
                    $sourceLines,
                    $anchorCursor,
                    $state,
                    $requireAnchorMatch,
                    $anchorIndex > 0,
                    $checkAmbiguity
                );

                $contextStart = $resolution['index'];
                $anchorCursor = $resolution['matchedForward']
                    ? $resolution['index'] + 1
                    : $resolution['index'];
            }

            $hunkSection = self::readSection($state->lines, $state->currentIndex);
            $contextMatch = Matcher::findContext(
                $sourceLines,
                $hunkSection->contextLines,
                $contextStart,
                $hunkSection->isEndOfFile
            );

            if (-1 === $contextMatch->matchedIndex) {
                $errorLabel = $hunkSection->isEndOfFile ? 'EOF context' : 'context';
                $expected = $hunkSection->contextLines[0] ?? '';
                $actual = $sourceLines[$contextStart] ?? '(end of file)';

                throw new DiffSyntaxException(
                    \sprintf(
                        'line %d unmatched %s at source line %d while matching %d context line(s); expected "%s" but found "%s"',
                        $state->currentIndex + 1,
                        $errorLabel,
                        $contextStart + 1,
                        \count($hunkSection->contextLines),
                        $expected,
                        $actual
                    )
                );
            }

            $state->fuzzScore += $contextMatch->fuzzScore;

            foreach ($hunkSection->diffChunks as $sectionChunk) {
                $diffChunks[] = new DiffChunk(
                    $sectionChunk->sourceIndex + $contextMatch->matchedIndex,
                    $sectionChunk->deletedLines,
                    $sectionChunk->insertedLines
                );
            }

            $sourceOffset = $contextMatch->matchedIndex + \count($hunkSection->contextLines);
            $state->currentIndex = $hunkSection->endIndex;
        }

        return new ParsedUpdate($diffChunks, $state->fuzzScore);
    }

    private static function consumePrefix(ParserState $state, string $linePrefix): string
    {
        $currentLine = $state->lines[$state->currentIndex] ?? null;

        if (null !== $currentLine && \str_starts_with($currentLine, $linePrefix)) {
            $state->currentIndex += 1;

            return \substr($currentLine, \strlen($linePrefix));
        }

        return '';
    }

    /**
     * @return array{0: list<string>, 1: int}
     */
    private static function readAnchors(ParserState $state): array
    {
        $anchors = [];
        $anchorCount = 0;

        while (true) {
            $startIndex = $state->currentIndex;
            $anchorText = self::consumePrefix($state, '@@ ');
            $consumed = $state->currentIndex !== $startIndex;

            if (!$consumed) {
                $currentLine = $state->lines[$state->currentIndex] ?? null;

                if ('@@' === $currentLine) {
                    $state->currentIndex += 1;
                    $consumed = true;
                }
            }

            if (!$consumed) {
                break;
            }

            $anchorCount += 1;

            if ('' !== Text::trim($anchorText)) {
                $anchors[] = $anchorText;
            }
        }

        return [$anchors, $anchorCount];
    }

    /**
     * @param list<string> $diffLines
     */
    private static function createState(array $diffLines): ParserState
    {
        return new ParserState([...$diffLines, self::TERMINATORS[0]], 0, 0);
    }

    private static function isDone(ParserState $state, bool $includeEndFile): bool
    {
        return $state->currentIndex >= \count($state->lines)
            || self::isTerminator($state->lines[$state->currentIndex] ?? '', $includeEndFile);
    }

    private static function isSectionBoundary(string $currentLine): bool
    {
        return \str_starts_with($currentLine, '@@') || self::isTerminator($currentLine, true);
    }

    private static function isTerminator(string $currentLine, bool $includeEndFile): bool
    {
        foreach (self::TERMINATORS as $terminator) {
            if (\str_starts_with($currentLine, $terminator)) {
                return true;
            }
        }

        return $includeEndFile && \str_starts_with($currentLine, self::END_FILE);
    }

    /**
     * @param list<string> $lines
     */
    private static function readSection(array $lines, int $startIndex): SectionResult
    {
        $contextLines = [];
        $deletedLines = [];
        $insertedLines = [];
        $diffChunks = [];
        $lineMode = self::MODE_KEEP;
        $lineIndex = $startIndex;
        $lineCount = \count($lines);

        while ($lineIndex < $lineCount) {
            $rawLine = $lines[$lineIndex];

            if (self::isSectionBoundary($rawLine) || '***' === $rawLine) {
                break;
            }

            if (\str_starts_with($rawLine, '***')) {
                throw new DiffSyntaxException(
                    \sprintf(
                        'line %d unexpected marker "%s" inside a diff section; expected context, deletion, addition, "*** End of File", or a section boundary',
                        $lineIndex + 1,
                        $rawLine
                    )
                );
            }

            $lineIndex += 1;
            $lastMode = $lineMode;
            $normalizedLine = '' === $rawLine ? ' ' : $rawLine;
            $prefix = $normalizedLine[0] ?? '';
            $resolvedMode = self::PREFIX_TO_MODE[$prefix] ?? null;

            if (null === $resolvedMode) {
                throw new DiffSyntaxException(
                    \sprintf(
                        'line %d unexpected line prefix "%s"; allowed prefixes are " " (context), "-" (delete), and "+" (add), or use a raw empty line for an empty context line',
                        $lineIndex,
                        $normalizedLine
                    )
                );
            }

            $lineMode = $resolvedMode;
            $unprefixedLine = \substr($normalizedLine, 1);

            if (self::MODE_KEEP === $lineMode && self::MODE_KEEP !== $lastMode) {
                if ([] !== $deletedLines || [] !== $insertedLines) {
                    $diffChunks[] = new DiffChunk(
                        \count($contextLines) - \count($deletedLines),
                        $deletedLines,
                        $insertedLines
                    );
                    $deletedLines = [];
                    $insertedLines = [];
                }
            }

            if (DiffLineType::DELETE === $lineMode) {
                $deletedLines[] = $unprefixedLine;
                $contextLines[] = $unprefixedLine;
            } elseif (DiffLineType::ADD === $lineMode) {
                $insertedLines[] = $unprefixedLine;
            } else {
                $contextLines[] = $unprefixedLine;
            }
        }

        if ([] !== $deletedLines || [] !== $insertedLines) {
            $diffChunks[] = new DiffChunk(
                \count($contextLines) - \count($deletedLines),
                $deletedLines,
                $insertedLines
            );
        }

        if ($lineIndex < $lineCount && self::END_FILE === $lines[$lineIndex]) {
            return new SectionResult($contextLines, $diffChunks, $lineIndex + 1, true);
        }

        if ($lineIndex === $startIndex) {
            $line = $lines[$lineIndex] ?? '';

            throw new DiffSyntaxException(
                \sprintf(
                    'line %d empty section: expected hunk content after anchors or at file start but got "%s"',
                    $lineIndex + 1,
                    $line
                )
            );
        }

        return new SectionResult($contextLines, $diffChunks, $lineIndex, false);
    }
}