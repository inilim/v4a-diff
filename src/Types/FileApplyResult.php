<?php

declare(strict_types=1);

namespace Inilim\V4A\Types;

/**
 * Result from applying a diff to a file.
 * @api
 */
final class FileApplyResult
{
    public function __construct(
        public readonly ApplyDiffResult $result,
        public readonly string $sourcePath,
        public readonly ?string $targetPath,
        public readonly bool $written,
        public readonly bool $deleted,
        public readonly bool $dryRun = false
    ) {
    }
}