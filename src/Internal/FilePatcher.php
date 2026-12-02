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
        ?string $targetPath
    ): FileApplyResult {
        $filesystem = new Filesystem();

        if (ApplyMode::CREATE === $mode) {
            if ($filesystem->exists($path)) {
                throw new \RuntimeException(\sprintf('file already exists: %s', $path));
            }

            $result = V4A::apply('', $diffText, ApplyMode::CREATE);
            self::writeAtomically($path, $result->text, null);

            return new FileApplyResult($result, $path, $path, true, false);
        }

        if (!FS::isFile($path)) {
            throw new \RuntimeException(\sprintf('file does not exist: %s', $path));
        }

        $sourceText = File::get($path)['result'];

        if (null === $sourceText) {
            throw new \RuntimeException(\sprintf('unable to read file: %s', $path));
        }

        $fileMode = self::detectFileMode($path);

        if (ApplyMode::DELETE === $mode) {
            $result = V4A::apply($sourceText, $diffText, ApplyMode::DELETE);

            try {
                $filesystem->remove($path);
            } catch (\Throwable $exception) {
                throw new \RuntimeException(
                    \sprintf('unable to delete file: %s', $path),
                    0,
                    $exception
                );
            }

            return new FileApplyResult($result, $path, null, false, true);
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
                $written = self::writeIfChanged($path, $result->text, $sourceText, $fileMode);

                return new FileApplyResult($result, $path, $path, $written, false);
            }

            if ($filesystem->exists($resolvedTarget)) {
                throw new \RuntimeException(
                    \sprintf('target file already exists: %s', $resolvedTarget)
                );
            }

            self::writeAtomically($resolvedTarget, $result->text, $fileMode);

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

            return new FileApplyResult($result, $path, $resolvedTarget, true, false);
        }

        $result = V4A::apply($sourceText, $diffText, ApplyMode::UPDATE);
        $written = self::writeIfChanged($path, $result->text, $sourceText, $fileMode);

        return new FileApplyResult($result, $path, $path, $written, false);
    }

    private static function detectFileMode(string $path): ?int
    {
        $permissions = FS::filePerms($path);

        if (null === $permissions) {
            return null;
        }

        return $permissions & 0777;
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

    private static function writeAtomically(string $path, string $content, ?int $mode): void
    {
        $filesystem = new Filesystem();
        $directory = \dirname($path);

        if (!FS::isDir($directory)) {
            try {
                $filesystem->mkdir($directory, 0777);
            } catch (\Throwable $exception) {
                throw new \RuntimeException(
                    \sprintf('unable to create directory: %s', $directory),
                    0,
                    $exception
                );
            }
        }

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

        $temporaryPath = \tempnam($directory, '.v4a-');

        if (false === $temporaryPath) {
            throw new \RuntimeException(
                \sprintf('unable to create temporary file in: %s', $directory)
            );
        }

        try {
            $handle = \fopen($temporaryPath, 'wb');

            if (false === $handle) {
                throw new \RuntimeException(
                    \sprintf('unable to open temporary file: %s', $temporaryPath)
                );
            }

            try {
                $length = \strlen($content);
                $offset = 0;

                while ($offset < $length) {
                    $written = \fwrite($handle, \substr($content, $offset));

                    if (false === $written || 0 === $written) {
                        throw new \RuntimeException(
                            \sprintf('unable to write temporary file: %s', $temporaryPath)
                        );
                    }

                    $offset += $written;
                }

                if (!\fflush($handle)) {
                    throw new \RuntimeException(
                        \sprintf('unable to flush temporary file: %s', $temporaryPath)
                    );
                }

                if (\function_exists('fsync')) {
                    \fsync($handle);
                }
            } finally {
                \fclose($handle);
            }

            $permissions = $mode;

            if (null === $permissions) {
                $permissions = 0666 & ~\umask();
            }

            try {
                $filesystem->chmod($temporaryPath, $permissions);
            } catch (\Throwable $exception) {
                throw new \RuntimeException(
                    \sprintf('unable to set permissions: %s', $temporaryPath),
                    0,
                    $exception
                );
            }

            try {
                $filesystem->rename($temporaryPath, $path, true);
            } catch (\Throwable $exception) {
                throw new \RuntimeException(
                    \sprintf('unable to replace file: %s', $path),
                    0,
                    $exception
                );
            }
        } catch (\Throwable $exception) {
            if (FS::isFile($temporaryPath)) {
                try {
                    $filesystem->remove($temporaryPath);
                } catch (\Throwable) {
                }
            }

            throw $exception;
        }
    }

    private static function writeIfChanged(
        string $path,
        string $text,
        string $sourceText,
        ?int $mode
    ): bool {
        if ($text === $sourceText) {
            return false;
        }

        self::writeAtomically($path, $text, $mode);

        return true;
    }
}