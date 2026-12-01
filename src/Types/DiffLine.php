<?php

declare(strict_types=1);

namespace Inilim\V4A\Types;

/**
 * Single line in structured diff.
 * @api
 */
final class DiffLine
{
    /**
     * @param list<CharSegment>|null $segments
     */
    public function __construct(
        public readonly string $type,
        public readonly string $value,
        public readonly ?int $oldLine,
        public readonly ?int $newLine,
        public readonly ?array $segments = null
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $data = [
            'type' => $this->type,
            'value' => $this->value,
            'oldLine' => $this->oldLine,
            'newLine' => $this->newLine,
        ];

        if (null !== $this->segments) {
            $data['segments'] = \array_map(
                static fn(CharSegment $segment): array => $segment->toArray(),
                $this->segments
            );
        }

        return $data;
    }
}