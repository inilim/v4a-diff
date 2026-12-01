<?php

declare(strict_types=1);

namespace Inilim\V4A\Types;

/**
 * Parsed section with context and chunks.
 * @internal
 */
final class SectionResult
{
    /**
     * @param list<string> $contextLines
     * @param list<DiffChunk> $diffChunks
     */
    public function __construct(
        public readonly array $contextLines,
        public readonly array $diffChunks,
        public readonly int $endIndex,
        public readonly bool $isEndOfFile
    ) {
    }
}