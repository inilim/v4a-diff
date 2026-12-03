<?php

declare(strict_types=1);

namespace Inilim\V4A\Internal;

use Inilim\Tool\FS;
use Inilim\V4A\Exception\FileOperationException;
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
                throw new FileOperationException(
                    \sprintf(
                        'unable to create directory for atomic write: %s (target: %s; reason: %s)',
                        $directory,
                        $path,
                        $exception->getMessage()
                    ),
                    0,
                    $exception
                );
            }
        }

        if (!FS::isDir($directory)) {
            throw new FileOperationException(
                \sprintf(
                    'target directory does not exist for atomic write: %s (target: %s)',
                    $directory,
                    $path
                )
            );
        }

        if (!\is_writable($directory)) {
            throw new FileOperationException(
                \sprintf(
                    'target directory is not writable for atomic write: %s (target: %s)',
                    $directory,
                    $path
                )
            );
        }

        $temporaryPath = \tempnam($directory, '.v4a-');

        if (false === $temporaryPath) {
            throw new FileOperationException(
                \sprintf(
                    'unable to create temporary file for atomic write in directory: %s (target: %s)',
                    $directory,
                    $path
                )
            );
        }

        try {
            $handle = \fopen($temporaryPath, 'wb');

            if (false === $handle) {
                throw new FileOperationException(
                    \sprintf(
                        'unable to open temporary file: %s (target: %s)',
                        $temporaryPath,
                        $path
                    )
                );
            }

            try {
                $length = \strlen($content);
                $offset = 0;

                while ($offset < $length) {
                    $written = \fwrite($handle, \substr($content, $offset));

                    if (false === $written || 0 === $written) {
                        throw new FileOperationException(
                            \sprintf(
                                'unable to write temporary file: %s (target: %s, offset: %d, total: %d)',
                                $temporaryPath,
                                $path,
                                $offset,
                                $length
                            )
                        );
                    }

                    $offset += $written;
                }

                if (!\fflush($handle)) {
                    throw new FileOperationException(
                        \sprintf(
                            'unable to flush temporary file: %s (target: %s)',
                            $temporaryPath,
                            $path
                        )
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
                throw new FileOperationException(
                    \sprintf(
                        'unable to set permissions on temporary file: %s (target: %s, mode: %o; reason: %s)',
                        $temporaryPath,
                        $path,
                        $permissions,
                        $exception->getMessage()
                    ),
                    0,
                    $exception
                );
            }

            try {
                $filesystem->rename($temporaryPath, $path, true);
            } catch (\Throwable $exception) {
                throw new FileOperationException(
                    \sprintf(
                        'unable to replace file: %s (temporary: %s; reason: %s)',
                        $path,
                        $temporaryPath,
                        $exception->getMessage()
                    ),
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