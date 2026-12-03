<?php

declare(strict_types=1);

namespace Inilim\Test;

use Inilim\V4A\Exception\DiffSyntaxException;
use Inilim\V4A\Exception\FileOperationException;
use Inilim\V4A\V4A;
use Inilim\Test\Support\V4ATestCase;

final class MultiFilePatchTest extends V4ATestCase
{
    private string $baseDir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->baseDir = \sys_get_temp_dir() . '/v4a-multi-' . \bin2hex(\random_bytes(8));
        $this->assertTrue(\mkdir($this->baseDir, 0777, true));
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->baseDir);

        parent::tearDown();
    }

    public function testAppliesAddUpdateDeleteAndMoveInOnePatch(): void
    {
        $this->write('update.txt', "old\nkeep");
        $this->write('delete.txt', 'bye');
        $this->write('move-source.txt', "move\nline");

        $patch = <<<'DIFF'
*** Begin Patch
*** Add File: added.txt
+hello
+world
*** Update File: update.txt
@@
-old
+new
 keep
*** Delete File: delete.txt
*** Update File: move-source.txt
*** Move to: moved.txt
@@
 move
-line
+changed
*** End Patch
DIFF;

        $result = V4A::applyFiles($patch, $this->baseDir);

        $this->assertCount(4, $result->files);
        $this->assertSame("hello\nworld", \file_get_contents($this->path('added.txt')));
        $this->assertSame("new\nkeep", \file_get_contents($this->path('update.txt')));
        $this->assertFalse(\file_exists($this->path('delete.txt')));
        $this->assertFalse(\file_exists($this->path('move-source.txt')));
        $this->assertSame("move\nchanged", \file_get_contents($this->path('moved.txt')));

        $this->assertSame($this->path('added.txt'), $result->files[0]->sourcePath);
        $this->assertSame($this->path('added.txt'), $result->files[0]->targetPath);
        $this->assertTrue($result->files[0]->written);
        $this->assertFalse($result->files[0]->deleted);

        $this->assertSame($this->path('delete.txt'), $result->files[2]->sourcePath);
        $this->assertNull($result->files[2]->targetPath);
        $this->assertFalse($result->files[2]->written);
        $this->assertTrue($result->files[2]->deleted);

        $this->assertSame($this->path('move-source.txt'), $result->files[3]->sourcePath);
        $this->assertSame($this->path('moved.txt'), $result->files[3]->targetPath);
        $this->assertTrue($result->files[3]->written);
        $this->assertFalse($result->files[3]->deleted);
    }

    public function testAppliesRealisticMultiFilePatchWithBlankSeparatorsAndLeadingMoveMarker(): void
    {
        $this->write('src/app.js', \implode("\n", [
            "import { init } from './core.js';",
            "import { oldHelper } from './helpers.js';",
            '',
            'function main() {',
            '    oldHelper();',
            '    init();',
            '}',
        ]));
        $this->write('src/legacy/deprecated.js', 'deprecated');
        $this->write('src/config/settings.json', \implode("\n", [
            '{',
            '    "debug": true,',
            '}',
        ]));

        $patch = <<<'DIFF'
*** Begin Patch
*** Add File: src/utils/logger.js
+// Новый файл: простой логгер
+export const log = (message) => {
+    console.log(`[LOG] ${message}`);
+};

*** Update File: src/app.js
@@ import { init } from './core.js';
-import { oldHelper } from './helpers.js';
+import { newHelper } from './helpers.js';
+import { log } from './utils/logger.js';
 
 function main() {
-    oldHelper();
+    newHelper();
+    log('Application started');
     init();
 }

*** Delete File: src/legacy/deprecated.js

*** Move to: src/config/new_settings.json
*** Update File: src/config/settings.json
@@
 {
-    "debug": true,
+    "debug": false,
+    "logLevel": "info"
 }
*** End Patch
DIFF;

        $result = V4A::applyFiles($patch, $this->baseDir);

        $this->assertCount(4, $result->files);
        $this->assertSame(
            \implode("\n", [
                '// Новый файл: простой логгер',
                'export const log = (message) => {',
                '    console.log(`[LOG] ${message}`);',
                '};',
            ]),
            \file_get_contents($this->path('src/utils/logger.js'))
        );
        $this->assertSame(
            \implode("\n", [
                "import { init } from './core.js';",
                "import { newHelper } from './helpers.js';",
                "import { log } from './utils/logger.js';",
                '',
                'function main() {',
                '    newHelper();',
                "    log('Application started');",
                '    init();',
                '}',
            ]),
            \file_get_contents($this->path('src/app.js'))
        );
        $this->assertFalse(\file_exists($this->path('src/legacy/deprecated.js')));
        $this->assertFalse(\file_exists($this->path('src/config/settings.json')));
        $this->assertSame(
            \implode("\n", [
                '{',
                '    "debug": false,',
                '    "logLevel": "info"',
                '}',
            ]),
            \file_get_contents($this->path('src/config/new_settings.json'))
        );

        $this->assertSame($this->path('src/utils/logger.js'), $result->files[0]->sourcePath);
        $this->assertTrue($result->files[0]->written);
        $this->assertSame($this->path('src/app.js'), $result->files[1]->sourcePath);
        $this->assertTrue($result->files[1]->written);
        $this->assertSame($this->path('src/legacy/deprecated.js'), $result->files[2]->sourcePath);
        $this->assertTrue($result->files[2]->deleted);
        $this->assertFalse($result->files[2]->written);
        $this->assertSame($this->path('src/config/settings.json'), $result->files[3]->sourcePath);
        $this->assertSame($this->path('src/config/new_settings.json'), $result->files[3]->targetPath);
        $this->assertTrue($result->files[3]->written);
        $this->assertSame(
            \implode("\n", [
                '{',
                '    "debug": false,',
                '    "logLevel": "info"',
                '}',
            ]),
            $result->files[3]->result->text
        );
    }

    public function testRelativePathsAndNestedDirectories(): void
    {
        $this->write('src/a.txt', 'a');

        $patch = <<<'DIFF'
*** Update File: src/a.txt
@@
-a
+b
*** Add File: nested/deep/b.txt
+content
DIFF;

        $result = V4A::applyFiles($patch, $this->baseDir);

        $this->assertCount(2, $result->files);
        $this->assertSame('b', \file_get_contents($this->path('src/a.txt')));
        $this->assertSame('content', \file_get_contents($this->path('nested/deep/b.txt')));
        $this->assertSame($this->path('src/a.txt'), $result->files[0]->sourcePath);
        $this->assertSame($this->path('nested/deep/b.txt'), $result->files[1]->sourcePath);
    }

    public function testMultipleUpdatesUseVirtualState(): void
    {
        $this->write('a.txt', '1');

        $patch = <<<'DIFF'
*** Update File: a.txt
@@
-1
+2
*** Update File: a.txt
@@
-2
+3
DIFF;

        $result = V4A::applyFiles($patch, $this->baseDir);

        $this->assertSame('3', \file_get_contents($this->path('a.txt')));
        $this->assertCount(2, $result->files);
        $this->assertTrue($result->files[0]->written);
        $this->assertTrue($result->files[1]->written);
    }

    public function testSyntaxErrorInLaterSectionLeavesEarlierChangesUnapplied(): void
    {
        $this->write('a.txt', 'a');
        $this->write('b.txt', 'b');

        $patch = <<<'DIFF'
*** Update File: a.txt
@@
-a
+A
*** Update File: b.txt
@@
-missing
+B
*** Add File: created.txt
+new
DIFF;

        $this->assertThrows(
            DiffSyntaxException::class,
            fn() => V4A::applyFiles($patch, $this->baseDir)
        );

        $this->assertSame('a', \file_get_contents($this->path('a.txt')));
        $this->assertSame('b', \file_get_contents($this->path('b.txt')));
        $this->assertFalse(\file_exists($this->path('created.txt')));
    }

    public function testCommitFailureRollsBackPreviouslyWrittenFiles(): void
    {
        $this->write('a.txt', 'original');
        $this->write('blocked', 'not a directory');

        $patch = <<<'DIFF'
*** Update File: a.txt
@@
-original
+changed
*** Add File: blocked/child.txt
+new
DIFF;

        $this->assertThrows(
            FileOperationException::class,
            fn() => V4A::applyFiles($patch, $this->baseDir),
            'directory path is a file'
        );

        $this->assertSame('original', \file_get_contents($this->path('a.txt')));
        $this->assertSame('not a directory', \file_get_contents($this->path('blocked')));
        $this->assertFalse(\file_exists($this->path('blocked/child.txt')));
    }

    public function testMoveToExistingTargetLeavesFilesUnchanged(): void
    {
        $this->write('a.txt', 'a');
        $this->write('b.txt', 'b');

        $patch = <<<'DIFF'
*** Update File: a.txt
*** Move to: b.txt
@@
-a
+A
DIFF;

        $this->assertThrows(
            FileOperationException::class,
            fn() => V4A::applyFiles($patch, $this->baseDir),
            'target file already exists'
        );

        $this->assertSame('a', \file_get_contents($this->path('a.txt')));
        $this->assertSame('b', \file_get_contents($this->path('b.txt')));
    }

    public function testMissingFileHeaderThrows(): void
    {
        $this->assertThrows(
            DiffSyntaxException::class,
            fn() => V4A::applyFiles("@@\n-a\n+b", $this->baseDir),
            'expected a file header'
        );
    }

    public function testMoveMarkerRequiresUpdateSection(): void
    {
        $patch = <<<'DIFF'
*** Add File: a.txt
+content
*** Move to: b.txt
DIFF;

        $this->assertThrows(
            DiffSyntaxException::class,
            fn() => V4A::applyFiles($patch, $this->baseDir),
            'move marker'
        );
    }

    public function testMoveMarkerBeforeNonUpdateHeaderThrows(): void
    {
        $patch = <<<'DIFF'
*** Add File: a.txt
+content
*** Move to: b.txt
*** Add File: c.txt
+content
DIFF;

        $this->assertThrows(
            DiffSyntaxException::class,
            fn() => V4A::applyFiles($patch, $this->baseDir),
            'move marker'
        );
    }

    public function testWhitespacePaddedFileHeaders(): void
    {
        $patch = "  *** Begin Patch  \n  *** Add File: padded.txt  \n+content\n  *** End Patch  ";

        $result = V4A::applyFiles($patch, $this->baseDir);

        $this->assertCount(1, $result->files);
        $this->assertSame('content', \file_get_contents($this->path('padded.txt')));
    }

    public function testApplyPatchAlias(): void
    {
        $this->write('a.txt', 'a');

        $patch = <<<'DIFF'
*** Update File: a.txt
@@
-a
+b
DIFF;

        V4A::applyPatch($patch, $this->baseDir);

        $this->assertSame('b', \file_get_contents($this->path('a.txt')));
    }

    private function path(string $relativePath): string
    {
        return $this->baseDir . DIRECTORY_SEPARATOR . $relativePath;
    }

    private function write(string $relativePath, string $content): void
    {
        $path = $this->path($relativePath);
        $directory = \dirname($path);

        if (!\is_dir($directory)) {
            $this->assertTrue(\mkdir($directory, 0777, true));
        }

        $this->assertNotFalse(\file_put_contents($path, $content));
    }

    private function removeDirectory(string $directory): void
    {
        if (!\is_dir($directory)) {
            return;
        }

        $items = \scandir($directory);

        if (false === $items) {
            return;
        }

        foreach ($items as $item) {
            if ('.' === $item || '..' === $item) {
                continue;
            }

            $path = $directory . DIRECTORY_SEPARATOR . $item;

            if (\is_dir($path)) {
                $this->removeDirectory($path);
                continue;
            }

            @\unlink($path);
        }

        @\rmdir($directory);
    }
}