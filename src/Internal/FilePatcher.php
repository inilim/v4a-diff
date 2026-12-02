<?php

declare(strict_types=1);

namespace Inilim\V4A\Internal;

use Inilim\Tool\File;
use Inilim\Tool\FS;
use Inilim\V4A\ApplyMode;
use Inilim\V4A\Parser;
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
                throw new \RuntimeException(\sprintf('file already exists: %s', $path));
            }

            self::assertDirectoryExists($path);

            $result = V4A::apply('', $diffText, ApplyMode::CREATE);

            if (!$dryRun) {
                AtomicFileWriter::write($path, $result->text, null);
            }

            return new FileApplyResult($result, $path, $path, true, false, $dryRun);
        }

        if (!FS::isFile($path)) {
            throw new \RuntimeException(\sprintf('file does not exist: %s', $path));
        }

        $sourceText = File::get($path)['result'];

        if (null === $sourceText) {
            throw new \RuntimeException(\sprintf('unable to read file: %s', $path));
        }

        $fileMode = AtomicFileWriter::detectMode($path);

        if (ApplyMode::DELETE === $mode) {
            $result = V4A::apply($sourceText, $diffText, ApplyMode::DELETE);

            if (!$dryRun) {
                try {
                    $filesystem->remove($path);
                } catch (\Throwable $exception) {
                    throw new \RuntimeException(
                        \sprintf('unable to delete file: %s', $path),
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
                throw new \RuntimeException('move target path is missing');
            }

            $result = V4A::apply($sourceText, $diffText, ApplyMode::MOVE);

            if ($path === $resolvedTarget) {
                $written = self::writeIfChanged(
                    $path,
                    $result->text,
                    $sourceText,
                    $fileMode,
                    $dryRun
                );

                return new FileApplyResult($result, $path, $path, $written, false, $dryRun);
            }

            if ($filesystem->exists($resolvedTarget)) {
                throw new \RuntimeException(
                    \sprintf('target file already exists: %s', $resolvedTarget)
                );
            }

            self::assertDirectoryExists($resolvedTarget);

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

                    throw new \RuntimeException(
                        \sprintf('unable to delete source file: %s', $path),
                        0,
                        $exception
                    );
                }
            }

            return new FileApplyResult($result, $path, $resolvedTarget, true, false, $dryRun);
        }

        $result = V4A::apply($sourceText, $diffText, ApplyMode::UPDATE);
        $written = self::writeIfChanged(
            $path,
            $result->text,
            $sourceText,
            $fileMode,
            $dryRun
        );

        return new FileApplyResult($result, $path, $path, $written, false, $dryRun);
    }

    private static function assertDirectoryExists(string $path): void
    {
        $directory = \dirname($path);

        if (!FS::isDir($directory)) {
            throw new \RuntimeException(
                \sprintf('directory does not exist: %s', $directory)
            );
        }

        if (!\is_writable($directory)) {
            throw new \RuntimeException(
                \sprintf('directory is not writable: %s', $directory)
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
        bool $dryRun
    ): bool {
        if ($text === $sourceText) {
            return false;
        }

        self::assertDirectoryExists($path);

        if (!$dryRun) {
            AtomicFileWriter::write($path, $text, $mode);
        }

        return true;
    }
}