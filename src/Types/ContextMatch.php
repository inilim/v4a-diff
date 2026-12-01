<?php

declare(strict_types=1);

namespace Inilim\V4A\Types;

/**
 * Fuzzy context match result.
 * @internal
 */
final class ContextMatch
{
    public function __construct(
        public readonly int $matchedIndex,
        public readonly int $fuzzScore
    ) {
    }
}