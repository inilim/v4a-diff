<?php

declare(strict_types=1);

namespace Inilim\V4A\Types;

/**
 * Intra-line segment in refined diff.
 * @api
 */
final class CharSegment
{
    public function __construct(
        public readonly string $type,
        public readonly string $value
    ) {
    }

    /**
     * @return array{type: string, value: string}
     */
    public function toArray(): array
    {
        return [
            'type' => $this->type,
            'value' => $this->value,
        ];
    }
}