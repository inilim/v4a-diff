<?php

declare(strict_types=1);

namespace Inilim\V4A\Types;

/**
 * Mutable parser state during processing.
 * @internal
 */
final class ParserState
{
    /**
     * @param list<string> $lines
     */
    public function __construct(
        public array $lines,
        public int $currentIndex,
        public int $fuzzScore
    ) {
    }
}