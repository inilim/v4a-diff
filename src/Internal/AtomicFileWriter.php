<?php

declare(strict_types=1);

namespace Inilim\V4A\Internal;

use Inilim\Tool\FS;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Transaction-safe helper for writing a single file.
 * @internal
 */
final class AtomicFileWriter
{
    private function __construct()
    {
    }

    public static function detectMode(string $path): ?int
    {
        $permissions = FS::filePerms($path);

        if (null === $permissions) {
            return null;
        }

        return $permissions & 0777;
    }

    public static function write(string $path, string $content, ?int $mode): void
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
}