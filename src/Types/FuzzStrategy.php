<?php

declare(strict_types=1);

namespace Inilim\V4A\Types;

/**
 * Fuzzy matching strategy with penalty.
 * @internal
 */
final class FuzzStrategy
{
    /**
     * @param \Closure(string): string $mapFn
     */
    public function __construct(
        public readonly \Closure $mapFn,
        public readonly int $fuzzScore
    ) {
    }
}