<?php

declare(strict_types=1);

namespace Inilim\Test\Support;

use Inilim\Tool\FS;
use Inilim\Tool\ID;
use Symfony\Component\Filesystem\Filesystem;

abstract class TempDirectoryTestCase extends V4ATestCase
{
    protected string $baseDir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->baseDir = \sys_get_temp_dir()
            . \DIRECTORY_SEPARATOR
            . 'v4a-test-'
            . ID::uuidv4();

        $directory = $this->baseDir;

        $this->assertTrue(\mkdir($this->baseDir, 0777, true));

        \register_shutdown_function(static function () use ($directory): void {
            @(new Filesystem)->remove($directory);
        });
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->baseDir);

        parent::tearDown();
    }

    protected function path(string $relativePath = ''): string
    {
        if ('' === $relativePath) {
            return $this->baseDir;
        }

        return $this->baseDir . \DIRECTORY_SEPARATOR . $relativePath;
    }

    protected function write(string $relativePath, string $content): string
    {
        $path = $this->path($relativePath);
        $directory = \dirname($path);

        if (!FS::isDir($directory)) {
            $this->assertTrue(\mkdir($directory, 0777, true));
        }

        $this->assertNotFalse(\file_put_contents($path, $content));

        return $path;
    }

    protected function removeDirectory(string $directory): void
    {
        if (!FS::isDir($directory)) {
            return;
        }

        (new Filesystem)->remove($directory);
    }
}
