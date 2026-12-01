<?php

declare(strict_types=1);

namespace Inilim\V4A\Types;

/**
 * Parsed update diff result.
 * @internal
 */
final class ParsedUpdate
{
    /**
     * @param list<DiffChunk> $diffChunks
     */
    public function __construct(
        public readonly array $diffChunks,
        public readonly int $fuzzScore
    ) {
    }
}