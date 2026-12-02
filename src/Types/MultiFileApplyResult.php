<?php

declare(strict_types=1);

namespace Inilim\V4A\Types;

/**
 * Result from applying a routed multi-file patch.
 * @api
 */
final class MultiFileApplyResult
{
    /**
     * @param list<FileApplyResult> $files
     */
    public function __construct(
        public readonly array $files,
        public readonly string $diff,
        public readonly string $basePath
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'files' => \array_map(
                static fn(FileApplyResult $file): array => [
                    'result' => $file->result->toArray(),
                    'sourcePath' => $file->sourcePath,
                    'targetPath' => $file->targetPath,
                    'written' => $file->written,
                    'deleted' => $file->deleted,
                ],
                $this->files
            ),
            'diff' => $this->diff,
            'basePath' => $this->basePath,
        ];
    }
}