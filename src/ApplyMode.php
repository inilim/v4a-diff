<?php

declare(strict_types=1);

namespace Inilim\V4A;

use Inilim\V4A\Exception\InvalidApplyModeException;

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

        try {
            return self::from($mode);
        } catch (\ValueError $exception) {
            $validModes = \array_map(
                static fn(self $case): string => $case->value,
                self::cases()
            );

            throw new InvalidApplyModeException(
                \sprintf(
                    'invalid apply mode "%s"; expected one of: %s',
                    $mode,
                    \implode(', ', $validModes)
                ),
                0,
                $exception
            );
        }
    }
}
