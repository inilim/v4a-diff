<?php

declare(strict_types=1);

namespace Inilim\V4A\Types;

/**
 * Single chunk of diff operations.
 * @internal
 */
final class DiffChunk
{
    /**
     * @param list<string> $deletedLines
     * @param list<string> $insertedLines
     */
    public function __construct(
        public readonly int $sourceIndex,
        public readonly array $deletedLines,
        public readonly array $insertedLines
    ) {
    }
}