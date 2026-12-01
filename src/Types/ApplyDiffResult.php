<?php

declare(strict_types=1);

namespace Inilim\V4A\Types;

/**
 * Result from applying a diff.
 * @api
 */
final class ApplyDiffResult
{
    /**
     * @param list<DiffLine> $diff
     */
    public function __construct(
        public readonly string $text,
        public readonly array $diff,
        public readonly string $source
    ) {
    }

    /**
     * @return array{text: string, diff: list<array<string, mixed>>, source: string}
     */
    public function toArray(): array
    {
        return [
            'text' => $this->text,
            'diff' => \array_map(
                static fn(DiffLine $line): array => $line->toArray(),
                $this->diff
            ),
            'source' => $this->source,
        ];
    }
}