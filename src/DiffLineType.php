<?php

declare(strict_types=1);

namespace Inilim\V4A;

/**
 * Diff line operation type constants.
 * @api
 */
final class DiffLineType
{
    public const ADD = 'add';
    public const DELETE = 'delete';
    public const EQUAL = 'equal';

    private function __construct()
    {
    }
}