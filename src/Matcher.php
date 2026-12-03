<?php

declare(strict_types=1);

namespace Inilim\V4A;

use Inilim\V4A\Exception\DiffSyntaxException;
use Inilim\V4A\Internal\Text;
use Inilim\V4A\Types\ContextMatch;
use Inilim\V4A\Types\FuzzStrategy;
use Inilim\V4A\Types\ParserState;

/**
 * Fuzzy line matching for diffs.
 * @internal
 */
final class Matcher
{
    private const EOF_FALLBACK_FUZZ = 10000;

    private function __construct()
    {
    }

    /**
     * @return list<FuzzStrategy>
     */
    public static function anchorStrategies(): array
    {
        return [
            new FuzzStrategy(static fn(string $line): string => $line, 0),
            new FuzzStrategy(static fn(string $line): string => Text::trim($line), 1),
            new FuzzStrategy(static fn(string $line): string => Text::normalizeUnicode($line), 10),
        ];
    }

    /**
     * @return list<FuzzStrategy>
     */
    public static function contextStrategies(): array
    {
        return [
            new FuzzStrategy(static fn(string $line): string => $line, 0),
            new FuzzStrategy(static fn(string $line): string => Text::trimEnd($line), 1),
            new FuzzStrategy(static fn(string $line): string => Text::collapseSpace($line), 50),
            new FuzzStrategy(static fn(string $line): string => Text::trim($line), 100),
            new FuzzStrategy(static fn(string $line): string => Text::normalizeUnicode($line), 1000),
        ];
    }

    /**
     * @param list<string> $sourceLines
     * @param list<string> $contextLines
     */
    public static function findContext(
        array $sourceLines,
        array $contextLines,
        int $startIndex,
        bool $isEndOfFile
    ): ContextMatch {
        if ($isEndOfFile) {
            $eofSourceLines = $sourceLines;

            if (
                [] !== $eofSourceLines
                && '' === $eofSourceLines[\count($eofSourceLines) - 1]
            ) {
                \array_pop($eofSourceLines);
            }

            $eofStart = \max(0, \count($eofSourceLines) - \count($contextLines));
            $eofMatch = self::findContextCore($eofSourceLines, $contextLines, $eofStart);

            if (-1 !== $eofMatch->matchedIndex) {
                return $eofMatch;
            }

            $fallbackMatch = self::findContextCore($sourceLines, $contextLines, $startIndex);

            return new ContextMatch(
                $fallbackMatch->matchedIndex,
                $fallbackMatch->fuzzScore + self::EOF_FALLBACK_FUZZ
            );
        }

        return self::findContextCore($sourceLines, $contextLines, $startIndex);
    }

    /**
     * @param list<string> $sourceLines
     */
    public static function resolveAnchor(
        string $anchorText,
        array $sourceLines,
        int $sourceOffset,
        ParserState $state
    ): int {
        return self::resolveAnchorMatch(
            $anchorText,
            $sourceLines,
            $sourceOffset,
            $state
        )['index'];
    }

    /**
     * @param list<string> $sourceLines
     * @return array{index: int, matchedForward: bool}
     */
    public static function resolveAnchorMatch(
        string $anchorText,
        array $sourceLines,
        int $sourceOffset,
        ParserState $state,
        bool $requireMatch = false,
        bool $forceForwardSearch = false,
        bool $checkAmbiguity = true
    ): array {
        $strategies = self::anchorStrategies();
        $sourceLineCount = \count($sourceLines);

        foreach ($strategies as $strategy) {
            $mapFn = $strategy->mapFn;
            $mappedAnchor = $mapFn($anchorText);
            $hasPreMatch = false;

            if (!$forceForwardSearch) {
                for (
                    $scanIndex = 0;
                    $scanIndex < $sourceOffset && $scanIndex < $sourceLineCount;
                    $scanIndex += 1
                ) {
                    if ($mapFn($sourceLines[$scanIndex]) === $mappedAnchor) {
                        $hasPreMatch = true;
                        break;
                    }
                }
            }

            if ($hasPreMatch) {
                return ['index' => $sourceOffset, 'matchedForward' => false];
            }

            $anchorIndex = self::searchLines($sourceLines, $anchorText, $sourceOffset, $mapFn);

            if (-1 !== $anchorIndex) {
                if ($checkAmbiguity && 0 === $strategy->fuzzScore) {
                    $secondIndex = self::searchLines(
                        $sourceLines,
                        $anchorText,
                        $anchorIndex + 1,
                        $mapFn
                    );

                    if (-1 !== $secondIndex) {
                        throw new DiffSyntaxException(
                            \sprintf(
                                'ambiguous anchor "%s" matches multiple source lines (%d and %d) from search start line %d; add surrounding context lines or stacked anchors to make it unique',
                                $anchorText,
                                $anchorIndex + 1,
                                $secondIndex + 1,
                                $sourceOffset + 1
                            )
                        );
                    }
                }

                $state->fuzzScore += $strategy->fuzzScore;

                return ['index' => $anchorIndex, 'matchedForward' => true];
            }
        }

        foreach ($strategies as $strategy) {
            $mapFn = $strategy->mapFn;
            $prefixIndex = self::searchLines(
                $sourceLines,
                $anchorText,
                $sourceOffset,
                $mapFn,
                true
            );

            if (-1 !== $prefixIndex) {
                $state->fuzzScore += $strategy->fuzzScore + 5;

                return ['index' => $prefixIndex, 'matchedForward' => true];
            }
        }

        if ($requireMatch) {
            throw new DiffSyntaxException(
                \sprintf(
                    'Invalid Anchor: %s (required stacked anchor was not found from source line %d)',
                    $anchorText,
                    $sourceOffset + 1
                )
            );
        }

        return ['index' => $sourceOffset, 'matchedForward' => false];
    }

    /**
     * @param list<string> $sourceLines
     * @param list<string> $contextLines
     */
    private static function findContextCore(
        array $sourceLines,
        array $contextLines,
        int $startIndex
    ): ContextMatch {
        if ([] === $contextLines) {
            return new ContextMatch($startIndex, 0);
        }

        $sourceLineCount = \count($sourceLines);

        foreach (self::contextStrategies() as $strategy) {
            $mapFn = $strategy->mapFn;

            for ($lineIndex = $startIndex; $lineIndex < $sourceLineCount; $lineIndex += 1) {
                if (self::sliceEquals($sourceLines, $contextLines, $lineIndex, $mapFn)) {
                    return new ContextMatch($lineIndex, $strategy->fuzzScore);
                }
            }
        }

        return new ContextMatch(-1, 0);
    }

    /**
     * @param list<string> $sourceLines
     */
    private static function searchLines(
        array $sourceLines,
        string $targetText,
        int $startIndex,
        \Closure $mapFn,
        bool $prefix = false
    ): int {
        $mappedTarget = $mapFn($targetText);

        if ($prefix && '' === $mappedTarget) {
            return -1;
        }

        $sourceLineCount = \count($sourceLines);

        for ($lineIndex = $startIndex; $lineIndex < $sourceLineCount; $lineIndex += 1) {
            $mapped = $mapFn($sourceLines[$lineIndex]);
            $isMatch = $prefix
                ? \str_starts_with($mapped, $mappedTarget)
                : $mapped === $mappedTarget;

            if ($isMatch) {
                return $lineIndex;
            }
        }

        return -1;
    }

    /**
     * @param list<string> $sourceLines
     * @param list<string> $targetLines
     */
    private static function sliceEquals(
        array $sourceLines,
        array $targetLines,
        int $startIndex,
        \Closure $mapFn
    ): bool {
        $sourceLineCount = \count($sourceLines);
        $targetLineCount = \count($targetLines);

        if ($startIndex + $targetLineCount > $sourceLineCount) {
            return false;
        }

        for ($lineIndex = 0; $lineIndex < $targetLineCount; $lineIndex += 1) {
            if (
                $mapFn($sourceLines[$startIndex + $lineIndex])
                !== $mapFn($targetLines[$lineIndex])
            ) {
                return false;
            }
        }

        return true;
    }
}