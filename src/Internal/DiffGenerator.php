<?php

declare(strict_types=1);

namespace Inilim\V4A\Internal;

use Inilim\V4A\DiffLineType;

/**
 * Builds V4A patches from two texts.
 * @internal
 */
final class DiffGenerator
{
    private const DEFAULT_CONTEXT = 3;

    private function __construct()
    {
    }

    public static function generate(
        ?string $sourceText,
        ?string $targetText,
        int $contextLines = self::DEFAULT_CONTEXT
    ): string {
        $sourceText = Text::normalizeNewlines($sourceText ?? '');
        $targetText = Text::normalizeNewlines($targetText ?? '');

        if ($sourceText === $targetText) {
            return '';
        }

        $contextLines = \max(0, $contextLines);
        $sourceLines = \explode("\n", $sourceText);
        $targetLines = \explode("\n", $targetText);
        $operations = self::buildOperations($sourceLines, $targetLines);
        $hunks = self::buildHunks($operations, $contextLines);

        if ([] === $hunks) {
            return '';
        }

        $patchLines = [];

        foreach ($hunks as $hunk) {
            $patchLines[] = '@@';

            for ($operationIndex = $hunk[0]; $operationIndex <= $hunk[1]; $operationIndex += 1) {
                $operation = $operations[$operationIndex];

                if (DiffLineType::ADD === $operation['type']) {
                    $patchLines[] = '+' . $operation['value'];
                } elseif (DiffLineType::DELETE === $operation['type']) {
                    $patchLines[] = '-' . $operation['value'];
                } else {
                    $patchLines[] = ' ' . $operation['value'];
                }
            }
        }

        return \implode("\n", $patchLines);
    }

    /**
     * @param list<string> $sourceLines
     * @param list<string> $targetLines
     * @return list<array{type: string, value: string}>
     */
    private static function buildOperations(array $sourceLines, array $targetLines): array
    {
        $sourceCount = \count($sourceLines);
        $targetCount = \count($targetLines);

        if (0 === $sourceCount && 0 === $targetCount) {
            return [];
        }

        if (0 === $sourceCount) {
            $operations = [];

            foreach ($targetLines as $targetLine) {
                $operations[] = ['type' => DiffLineType::ADD, 'value' => $targetLine];
            }

            return $operations;
        }

        if (0 === $targetCount) {
            $operations = [];

            foreach ($sourceLines as $sourceLine) {
                $operations[] = ['type' => DiffLineType::DELETE, 'value' => $sourceLine];
            }

            return $operations;
        }

        $maxDistance = $sourceCount + $targetCount;
        $offset = $maxDistance;
        $v = \array_fill(0, 2 * $maxDistance + 1, 0);
        $trace = [];

        for ($distance = 0; $distance <= $maxDistance; $distance += 1) {
            $trace[] = $v;

            for ($diagonal = -$distance; $diagonal <= $distance; $diagonal += 2) {
                if (
                    $diagonal === -$distance
                    || (
                        $diagonal !== $distance
                        && $v[$offset + $diagonal - 1] < $v[$offset + $diagonal + 1]
                    )
                ) {
                    $x = $v[$offset + $diagonal + 1];
                } else {
                    $x = $v[$offset + $diagonal - 1] + 1;
                }

                $y = $x - $diagonal;

                while (
                    $x < $sourceCount
                    && $y < $targetCount
                    && $sourceLines[$x] === $targetLines[$y]
                ) {
                    $x += 1;
                    $y += 1;
                }

                $v[$offset + $diagonal] = $x;

                if ($x >= $sourceCount && $y >= $targetCount) {
                    return self::backtrack($trace, $sourceLines, $targetLines, $distance, $offset);
                }
            }
        }

        return [];
    }

    /**
     * @param list<array<int, int>> $trace
     * @param list<string> $sourceLines
     * @param list<string> $targetLines
     * @return list<array{type: string, value: string}>
     */
    private static function backtrack(
        array $trace,
        array $sourceLines,
        array $targetLines,
        int $distance,
        int $offset
    ): array {
        $operations = [];
        $x = \count($sourceLines);
        $y = \count($targetLines);

        for ($currentDistance = $distance; 0 < $currentDistance; $currentDistance -= 1) {
            $v = $trace[$currentDistance];
            $diagonal = $x - $y;

            if (
                $diagonal === -$currentDistance
                || (
                    $diagonal !== $currentDistance
                    && $v[$offset + $diagonal - 1] < $v[$offset + $diagonal + 1]
                )
            ) {
                $previousDiagonal = $diagonal + 1;
            } else {
                $previousDiagonal = $diagonal - 1;
            }

            $previousX = $v[$offset + $previousDiagonal];
            $previousY = $previousX - $previousDiagonal;

            while ($x > $previousX && $y > $previousY) {
                $operations[] = [
                    'type' => DiffLineType::EQUAL,
                    'value' => $sourceLines[$x - 1],
                ];
                $x -= 1;
                $y -= 1;
            }

            if ($x === $previousX) {
                $operations[] = [
                    'type' => DiffLineType::ADD,
                    'value' => $targetLines[$y - 1],
                ];
                $y -= 1;
            } else {
                $operations[] = [
                    'type' => DiffLineType::DELETE,
                    'value' => $sourceLines[$x - 1],
                ];
                $x -= 1;
            }
        }

        while (0 < $x && 0 < $y) {
            $operations[] = [
                'type' => DiffLineType::EQUAL,
                'value' => $sourceLines[$x - 1],
            ];
            $x -= 1;
            $y -= 1;
        }

        while (0 < $x) {
            $operations[] = [
                'type' => DiffLineType::DELETE,
                'value' => $sourceLines[$x - 1],
            ];
            $x -= 1;
        }

        while (0 < $y) {
            $operations[] = [
                'type' => DiffLineType::ADD,
                'value' => $targetLines[$y - 1],
            ];
            $y -= 1;
        }

        return \array_reverse($operations);
    }

    /**
     * @param list<array{type: string, value: string}> $operations
     * @return list<array{0: int, 1: int}>
     */
    private static function buildHunks(array $operations, int $contextLines): array
    {
        $operationCount = \count($operations);
        $changeIndexes = [];

        foreach ($operations as $operationIndex => $operation) {
            if (DiffLineType::EQUAL !== $operation['type']) {
                $changeIndexes[] = $operationIndex;
            }
        }

        if ([] === $changeIndexes) {
            return [];
        }

        $hunks = [];
        $firstChange = $changeIndexes[0];
        $hunkStart = \max(0, $firstChange - $contextLines);
        $hunkEnd = \min($operationCount - 1, $firstChange + $contextLines);
        $changeCount = \count($changeIndexes);

        for ($changeIndex = 1; $changeIndex < $changeCount; $changeIndex += 1) {
            $currentChange = $changeIndexes[$changeIndex];
            $currentStart = \max(0, $currentChange - $contextLines);
            $currentEnd = \min($operationCount - 1, $currentChange + $contextLines);

            if ($currentStart <= $hunkEnd + 1) {
                if ($currentEnd > $hunkEnd) {
                    $hunkEnd = $currentEnd;
                }

                continue;
            }

            $hunks[] = [$hunkStart, $hunkEnd];
            $hunkStart = $currentStart;
            $hunkEnd = $currentEnd;
        }

        $hunks[] = [$hunkStart, $hunkEnd];
        $expandedHunks = self::expandPureInsertionHunks($hunks, $operations);

        return self::mergeHunks($expandedHunks);
    }

    /**
     * @param list<array{0: int, 1: int}> $hunks
     * @param list<array{type: string, value: string}> $operations
     * @return list<array{0: int, 1: int}>
     */
    private static function expandPureInsertionHunks(array $hunks, array $operations): array
    {
        $operationCount = \count($operations);

        foreach ($hunks as $hunkIndex => $hunk) {
            $start = $hunk[0];
            $end = $hunk[1];
            $hasOnlyAdds = true;

            for ($operationIndex = $start; $operationIndex <= $end; $operationIndex += 1) {
                if (DiffLineType::ADD !== $operations[$operationIndex]['type']) {
                    $hasOnlyAdds = false;
                    break;
                }
            }

            if (!$hasOnlyAdds) {
                continue;
            }

            if (0 < $start && DiffLineType::EQUAL === $operations[$start - 1]['type']) {
                $start -= 1;
            } elseif (
                $operationCount > $end + 1
                && DiffLineType::EQUAL === $operations[$end + 1]['type']
            ) {
                $end += 1;
            }

            $hunks[$hunkIndex] = [$start, $end];
        }

        return $hunks;
    }

    /**
     * @param list<array{0: int, 1: int}> $hunks
     * @return list<array{0: int, 1: int}>
     */
    private static function mergeHunks(array $hunks): array
    {
        $merged = [];

        foreach ($hunks as $hunk) {
            $lastIndex = \count($merged) - 1;

            if (-1 !== $lastIndex && $hunk[0] <= $merged[$lastIndex][1]) {
                if ($hunk[1] > $merged[$lastIndex][1]) {
                    $merged[$lastIndex][1] = $hunk[1];
                }

                continue;
            }

            $merged[] = $hunk;
        }

        return $merged;
    }
}