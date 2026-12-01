<?php

declare(strict_types=1);

namespace Inilim\V4A;

use Inilim\V4A\Internal\Text;
use Inilim\V4A\Types\CharSegment;
use Inilim\V4A\Types\DiffLine;

/**
 * Intra-line diff refiner.
 * @internal
 */
final class Refiner
{
    private function __construct()
    {
    }

    /**
     * @return list<DiffLine>
     */
    public static function refine(mixed $diffLines): array
    {
        if (!\is_array($diffLines)) {
            return [];
        }

        $input = \array_values($diffLines);
        $refined = [];
        $lineIndex = 0;
        $lineCount = \count($input);

        while ($lineIndex < $lineCount) {
            $deleteStart = $lineIndex;

            while ($lineIndex < $lineCount) {
                $line = $input[$lineIndex];

                if (!$line instanceof DiffLine) {
                    break;
                }

                if (DiffLineType::DELETE !== $line->type) {
                    break;
                }

                $lineIndex += 1;
            }

            $addStart = $lineIndex;

            while ($lineIndex < $lineCount) {
                $line = $input[$lineIndex];

                if (!$line instanceof DiffLine) {
                    break;
                }

                if (DiffLineType::ADD !== $line->type) {
                    break;
                }

                $lineIndex += 1;
            }

            $deletedLines = \array_slice($input, $deleteStart, $addStart - $deleteStart);
            $addedLines = \array_slice($input, $addStart, $lineIndex - $addStart);

            if ([] !== $deletedLines && [] !== $addedLines) {
                self::pushPaired($refined, $deletedLines, $addedLines);
            } elseif ([] !== $deletedLines || [] !== $addedLines) {
                foreach ($deletedLines as $line) {
                    $refined[] = $line;
                }

                foreach ($addedLines as $line) {
                    $refined[] = $line;
                }
            } else {
                $refined[] = $input[$lineIndex];
                $lineIndex += 1;
            }
        }

        return $refined;
    }

    /**
     * @param list<string> $oldGraphemes
     * @param list<string> $newGraphemes
     * @return list<int>
     */
    private static function buildLcsTable(array $oldGraphemes, array $newGraphemes): array
    {
        $oldCount = \count($oldGraphemes);
        $newCount = \count($newGraphemes);
        $rowWidth = $newCount + 1;
        $table = \array_fill(0, ($oldCount + 1) * $rowWidth, 0);

        for ($oldIndex = $oldCount - 1; 0 <= $oldIndex; $oldIndex -= 1) {
            $rowStart = $oldIndex * $rowWidth;
            $nextRowStart = $rowStart + $rowWidth;

            for ($newIndex = $newCount - 1; 0 <= $newIndex; $newIndex -= 1) {
                $table[$rowStart + $newIndex] = $oldGraphemes[$oldIndex]
                    === $newGraphemes[$newIndex]
                    ? $table[$nextRowStart + $newIndex + 1] + 1
                    : \max(
                        $table[$nextRowStart + $newIndex],
                        $table[$rowStart + $newIndex + 1]
                    );
            }
        }

        return $table;
    }

    /**
     * @return list<CharSegment>
     */
    private static function diffGraphemes(string $oldText, string $newText): array
    {
        $oldGraphemes = self::toGraphemes($oldText);
        $newGraphemes = self::toGraphemes($newText);
        $oldCount = \count($oldGraphemes);
        $newCount = \count($newGraphemes);
        $maxPrefix = \min($oldCount, $newCount);
        $prefix = 0;

        while ($prefix < $maxPrefix && $oldGraphemes[$prefix] === $newGraphemes[$prefix]) {
            $prefix += 1;
        }

        $suffix = 0;
        $maxSuffix = $maxPrefix - $prefix;

        while (
            $suffix < $maxSuffix
            && $oldGraphemes[$oldCount - 1 - $suffix] === $newGraphemes[$newCount - 1 - $suffix]
        ) {
            $suffix += 1;
        }

        $oldMiddle = \array_slice(
            $oldGraphemes,
            $prefix,
            $oldCount - $prefix - $suffix
        );
        $newMiddle = \array_slice(
            $newGraphemes,
            $prefix,
            $newCount - $prefix - $suffix
        );
        $segments = [];

        if (0 < $prefix) {
            $segments[] = new CharSegment(
                DiffLineType::EQUAL,
                \implode('', \array_slice($oldGraphemes, 0, $prefix))
            );
        }

        self::diffMiddle($oldMiddle, $newMiddle, $segments);

        if (0 < $suffix) {
            $segments[] = new CharSegment(
                DiffLineType::EQUAL,
                \implode('', \array_slice($oldGraphemes, $oldCount - $suffix))
            );
        }

        return $segments;
    }

    /**
     * @param list<string> $oldGraphemes
     * @param list<string> $newGraphemes
     * @param list<CharSegment> $segments
     */
    private static function diffMiddle(
        array $oldGraphemes,
        array $newGraphemes,
        array &$segments
    ): void {
        if ([] === $oldGraphemes) {
            foreach ($newGraphemes as $grapheme) {
                self::pushSegment($segments, DiffLineType::ADD, $grapheme);
            }

            return;
        }

        if ([] === $newGraphemes) {
            foreach ($oldGraphemes as $grapheme) {
                self::pushSegment($segments, DiffLineType::DELETE, $grapheme);
            }

            return;
        }

        $oldCount = \count($oldGraphemes);
        $newCount = \count($newGraphemes);
        $rowWidth = $newCount + 1;
        $table = self::buildLcsTable($oldGraphemes, $newGraphemes);
        $oldIndex = 0;
        $newIndex = 0;

        while ($oldIndex < $oldCount && $newIndex < $newCount) {
            if ($oldGraphemes[$oldIndex] === $newGraphemes[$newIndex]) {
                self::pushSegment($segments, DiffLineType::EQUAL, $oldGraphemes[$oldIndex]);
                $oldIndex += 1;
                $newIndex += 1;
            } elseif (
                $table[($oldIndex + 1) * $rowWidth + $newIndex]
                >= $table[$oldIndex * $rowWidth + $newIndex + 1]
            ) {
                self::pushSegment($segments, DiffLineType::DELETE, $oldGraphemes[$oldIndex]);
                $oldIndex += 1;
            } else {
                self::pushSegment($segments, DiffLineType::ADD, $newGraphemes[$newIndex]);
                $newIndex += 1;
            }
        }

        while ($oldIndex < $oldCount) {
            self::pushSegment($segments, DiffLineType::DELETE, $oldGraphemes[$oldIndex]);
            $oldIndex += 1;
        }

        while ($newIndex < $newCount) {
            self::pushSegment($segments, DiffLineType::ADD, $newGraphemes[$newIndex]);
            $newIndex += 1;
        }
    }

    /**
     * @param list<DiffLine> $refined
     * @param list<DiffLine> $deletedLines
     * @param list<DiffLine> $addedLines
     */
    private static function pushPaired(
        array &$refined,
        array $deletedLines,
        array $addedLines
    ): void {
        $pairCount = \min(\count($deletedLines), \count($addedLines));
        $deleteOutput = $deletedLines;
        $addOutput = $addedLines;

        for ($pairIndex = 0; $pairIndex < $pairCount; $pairIndex += 1) {
            $deletedLine = $deletedLines[$pairIndex];
            $addedLine = $addedLines[$pairIndex];
            $segments = self::diffGraphemes($deletedLine->value, $addedLine->value);
            $deleteSegments = \array_values(
                \array_filter(
                    $segments,
                    static fn(CharSegment $segment): bool => DiffLineType::ADD !== $segment->type
                )
            );
            $addSegments = \array_values(
                \array_filter(
                    $segments,
                    static fn(CharSegment $segment): bool => DiffLineType::DELETE !== $segment->type
                )
            );

            $deleteOutput[$pairIndex] = new DiffLine(
                $deletedLine->type,
                $deletedLine->value,
                $deletedLine->oldLine,
                $deletedLine->newLine,
                $deleteSegments
            );
            $addOutput[$pairIndex] = new DiffLine(
                $addedLine->type,
                $addedLine->value,
                $addedLine->oldLine,
                $addedLine->newLine,
                $addSegments
            );
        }

        foreach ($deleteOutput as $line) {
            $refined[] = $line;
        }

        foreach ($addOutput as $line) {
            $refined[] = $line;
        }
    }

    /**
     * @param list<CharSegment> $segments
     */
    private static function pushSegment(array &$segments, string $type, string $value): void
    {
        $lastIndex = \count($segments) - 1;

        if (-1 !== $lastIndex && $segments[$lastIndex]->type === $type) {
            $segments[$lastIndex] = new CharSegment(
                $type,
                $segments[$lastIndex]->value . $value
            );

            return;
        }

        $segments[] = new CharSegment($type, $value);
    }

    /**
     * @return list<string>
     */
    private static function toGraphemes(string $text): array
    {
        return Text::splitGraphemes($text);
    }
}