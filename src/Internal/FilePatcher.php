<?php

declare(strict_types=1);

namespace Inilim\V4A\Internal;

use Inilim\Tool\File;
use Inilim\Tool\FS;
use Inilim\V4A\ApplyMode;
use Inilim\V4A\Exception\DiffSyntaxException;
use Inilim\V4A\Exception\FileOperationException;
use Inilim\V4A\Parser;
use Inilim\V4A\Types\ApplyDiffResult;
use Inilim\V4A\Types\FileApplyResult;
use Inilim\V4A\V4A;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Safe file adapter for V4A.
 * @internal
 */
final class FilePatcher
{
    private const MOVE_TO_PREFIX = '*** Move to:';

    private function __construct() {}

    public static function apply(
        string $path,
        string $diffText,
        ApplyMode $mode,
        ?string $targetPath,
        bool $dryRun = false
    ): FileApplyResult {
        $filesystem = new Filesystem();

        if (ApplyMode::CREATE === $mode) {
            if ($filesystem->exists($path)) {
                throw new FileOperationException(
                    \sprintf('file already exists for create operation: %s', $path)
                );
            }

            self::assertDirectoryExists($path, 'create');

            $result = self::applyStringForFile($path, '', $diffText, ApplyMode::CREATE);

            if (!$dryRun) {
                AtomicFileWriter::write($path, $result->text, null);
            }

            return new FileApplyResult($result, $path, $path, true, false, $dryRun);
        }

        if (!FS::isFile($path)) {
            throw new FileOperationException(
                \sprintf('file does not exist for %s operation: %s', $mode->value, $path)
            );
        }

        $sourceText = File::get($path)['result'];

        if (null === $sourceText) {
            throw new FileOperationException(
                \sprintf('unable to read file for %s operation: %s', $mode->value, $path)
            );
        }

        $fileMode = AtomicFileWriter::detectMode($path);

        if (ApplyMode::DELETE === $mode) {
            $result = self::applyStringForFile($path, $sourceText, $diffText, ApplyMode::DELETE);

            if (!$dryRun) {
                try {
                    $filesystem->remove($path);
                } catch (\Throwable $exception) {
                    throw new FileOperationException(
                        \sprintf(
                            'unable to delete file for delete operation: %s (reason: %s)',
                            $path,
                            $exception->getMessage()
                        ),
                        0,
                        $exception
                    );
                }
            }

            return new FileApplyResult($result, $path, null, false, true, $dryRun);
        }

        if (ApplyMode::MOVE === $mode) {
            $resolvedTarget = $targetPath;

            if (null === $resolvedTarget || '' === $resolvedTarget) {
                $resolvedTarget = self::extractMoveTarget($diffText);
            }

            if (null === $resolvedTarget || '' === $resolvedTarget) {
                throw new FileOperationException(
                    \sprintf(
                        'move target path is missing for source file: %s; provide targetPath or "*** Move to:"',
                        $path
                    )
                );
            }

            $result = self::applyStringForFile($path, $sourceText, $diffText, ApplyMode::MOVE);

            if ($path === $resolvedTarget) {
                $written = self::writeIfChanged(
                    $path,
                    $result->text,
                    $sourceText,
                    $fileMode,
                    $dryRun,
                    'move'
                );

                return new FileApplyResult($result, $path, $path, $written, false, $dryRun);
            }

            if ($filesystem->exists($resolvedTarget)) {
                throw new FileOperationException(
                    \sprintf(
                        'target file already exists for move operation: %s (source: %s)',
                        $resolvedTarget,
                        $path
                    )
                );
            }

            self::assertDirectoryExists($resolvedTarget, 'move target');

            if (!$dryRun) {
                AtomicFileWriter::write($resolvedTarget, $result->text, $fileMode);

                try {
                    $filesystem->remove($path);
                } catch (\Throwable $exception) {
                    if (FS::isFile($resolvedTarget)) {
                        try {
                            $filesystem->remove($resolvedTarget);
                        } catch (\Throwable) {
                        }
                    }

                    throw new FileOperationException(
                        \sprintf(
                            'unable to delete source file for move operation: %s (target: %s; reason: %s)',
                            $path,
                            $resolvedTarget,
                            $exception->getMessage()
                        ),
                        0,
                        $exception
                    );
                }
            }

            return new FileApplyResult($result, $path, $resolvedTarget, true, false, $dryRun);
        }

        $result = self::applyStringForFile($path, $sourceText, $diffText, ApplyMode::UPDATE);
        $written = self::writeIfChanged(
            $path,
            $result->text,
            $sourceText,
            $fileMode,
            $dryRun,
            'update'
        );

        return new FileApplyResult($result, $path, $path, $written, false, $dryRun);
    }

    private static function applyStringForFile(
        string $path,
        string $sourceText,
        string $diffText,
        ApplyMode $mode
    ): ApplyDiffResult {
        try {
            return V4A::apply($sourceText, $diffText, $mode);
        } catch (DiffSyntaxException $exception) {
            throw new DiffSyntaxException(
                \sprintf(
                    'file "%s" (%s operation): %s',
                    $path,
                    $mode->value,
                    $exception->getMessage()
                ),
                0,
                $exception
            );
        }
    }

    private static function assertDirectoryExists(string $path, string $operation): void
    {
        $directory = \dirname($path);

        if (!FS::isDir($directory)) {
            throw new FileOperationException(
                \sprintf(
                    'directory does not exist for %s operation: %s (path: %s)',
                    $operation,
                    $directory,
                    $path
                )
            );
        }

        if (!\is_writable($directory)) {
            throw new FileOperationException(
                \sprintf(
                    'directory is not writable for %s operation: %s (path: %s)',
                    $operation,
                    $directory,
                    $path
                )
            );
        }
    }

    private static function extractMoveTarget(string $diffText): ?string
    {
        $lines = Parser::normalizeDiffLines($diffText);

        foreach ($lines as $line) {
            $trimmedLine = Text::trim($line);

            if (!\str_starts_with($trimmedLine, self::MOVE_TO_PREFIX)) {
                continue;
            }

            $target = Text::trim(\substr($trimmedLine, \strlen(self::MOVE_TO_PREFIX)));

            if ('' === $target) {
                return null;
            }

            return $target;
        }

        return null;
    }

    private static function writeIfChanged(
        string $path,
        string $text,
        string $sourceText,
        ?int $mode,
        bool $dryRun,
        string $operation
    ): bool {
        if ($text === $sourceText) {
            return false;
        }

        self::assertDirectoryExists($path, $operation);

        if (!$dryRun) {
            AtomicFileWriter::write($path, $text, $mode);
        }

        return true;
    }
}