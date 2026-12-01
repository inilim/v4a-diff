<?php

declare(strict_types=1);

namespace Inilim\V4A;

/**
 * Diff application mode selector.
 * @api
 */
enum ApplyMode: string
{
    case CREATE = 'create';
    case DELETE = 'delete';
    case MOVE = 'move';
    case UPDATE = 'update';

    /**
     * Normalize string or enum mode.
     * @internal
     */
    public static function fromInput(ApplyMode|string $mode): self
    {
        if ($mode instanceof self) {
            return $mode;
        }

        return self::from($mode);
    }
}