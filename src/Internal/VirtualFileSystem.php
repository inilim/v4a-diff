<?php

declare(strict_types=1);

namespace Inilim\V4A\Internal;

use Inilim\Tool\File;
use Inilim\Tool\FS;
use Inilim\V4A\Exception\FileOperationException;

/**
 * In-memory overlay over project files for transactional patch application.
 * @internal
 */
final class VirtualFileSystem
{
    /**
     * @var array<string, array{exists: bool, content: string, mode: int|null}>
     */
    private array $states = [];

    /**
     * @var array<string, array{exists: bool, content: string, mode: int|null}>
     */
    private array $originals = [];

    /**
     * @return array{exists: bool, content: string, mode: int|null}
     */
    public function read(string $path): array
    {
        if (!isset($this->states[$path])) {
            $state = self::readDisk($path);
            $this->originals[$path] = $state;
            $this->states[$path] = $state;
        }

        return $this->states[$path];
    }

    public function write(string $path, string $content, ?int $mode): void
    {
        $this->read($path);
        $this->states[$path] = [
            'exists' => true,
            'content' => $content,
            'mode' => $mode,
        ];
    }

    public function remove(string $path): void
    {
        $this->read($path);
        $this->states[$path] = [
            'exists' => false,
            'content' => '',
            'mode' => null,
        ];
    }

    /**
     * @return array<string, array{exists: bool, content: string, mode: int|null}>
     */
    public function states(): array
    {
        return $this->states;
    }

    /**
     * @return array<string, array{exists: bool, content: string, mode: int|null}>
     */
    public function originals(): array
    {
        return $this->originals;
    }

    /**
     * @return array{exists: bool, content: string, mode: int|null}
     */
    private static function readDisk(string $path): array
    {
        if (FS::isDir($path)) {
            throw new FileOperationException(
                \sprintf('path is a directory in virtual filesystem: %s', $path)
            );
        }

        if (!FS::isFile($path)) {
            return [
                'exists' => false,
                'content' => '',
                'mode' => null,
            ];
        }

        $content = File::get($path)['result'];

        if (null === $content) {
            throw new FileOperationException(
                \sprintf('unable to read file for virtual filesystem: %s', $path)
            );
        }

        return [
            'exists' => true,
            'content' => $content,
            'mode' => AtomicFileWriter::detectMode($path),
        ];
    }
}