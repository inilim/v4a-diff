<?php

declare(strict_types=1);

namespace Inilim\Test;

use Inilim\V4A\Exception\DiffSyntaxException;
use Inilim\V4A\Exception\FileOperationException;
use Inilim\V4A\V4A;
use Inilim\Test\Support\TempDirectoryTestCase;

final class MultiFilePatchTest extends TempDirectoryTestCase
{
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

    public function testCreateThenUpdateUsesVirtualState(): void
    {
        $patch = <<<'DIFF'
*** Add File: created-then-updated.txt
+one
*** Update File: created-then-updated.txt
@@
-one
+two
DIFF;

        $result = V4A::applyFiles($patch, $this->baseDir);

        $this->assertSame('two', \file_get_contents($this->path('created-then-updated.txt')));
        $this->assertCount(2, $result->files);
        $this->assertSame('one', $result->files[0]->result->text);
        $this->assertSame('two', $result->files[1]->result->text);
        $this->assertTrue($result->files[0]->written);
        $this->assertTrue($result->files[1]->written);
    }

    public function testMovedFileCanBeUpdatedAgainInSamePatch(): void
    {
        $this->write('multi-move-source.txt', 'one');

        $patch = <<<'DIFF'
*** Update File: multi-move-source.txt
*** Move to: multi-move-target.txt
@@
-one
+two
*** Update File: multi-move-target.txt
@@
-two
+three
DIFF;

        $result = V4A::applyFiles($patch, $this->baseDir);

        $this->assertFalse(\file_exists($this->path('multi-move-source.txt')));
        $this->assertSame('three', \file_get_contents($this->path('multi-move-target.txt')));
        $this->assertCount(2, $result->files);
        $this->assertSame($this->path('multi-move-target.txt'), $result->files[0]->targetPath);
        $this->assertSame($this->path('multi-move-target.txt'), $result->files[1]->sourcePath);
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

    public function testMoveToSamePathAppliesAsUpdate(): void
    {
        $this->write('same-path.txt', 'a');

        $patch = <<<'DIFF'
*** Update File: same-path.txt
*** Move to: same-path.txt
@@
-a
+b
DIFF;

        $result = V4A::applyFiles($patch, $this->baseDir);

        $this->assertSame('b', \file_get_contents($this->path('same-path.txt')));
        $this->assertCount(1, $result->files);
        $this->assertSame($this->path('same-path.txt'), $result->files[0]->sourcePath);
        $this->assertSame($this->path('same-path.txt'), $result->files[0]->targetPath);
        $this->assertTrue($result->files[0]->written);
    }

    public function testAddFileExistingThrows(): void
    {
        $this->write('existing-add.txt', 'existing');

        $patch = <<<'DIFF'
*** Add File: existing-add.txt
+new
DIFF;

        $this->assertThrows(
            FileOperationException::class,
            fn() => V4A::applyFiles($patch, $this->baseDir),
            'file already exists'
        );

        $this->assertSame('existing', \file_get_contents($this->path('existing-add.txt')));
    }

    public function testDeleteMissingFileThrows(): void
    {
        $patch = <<<'DIFF'
*** Delete File: missing-delete.txt
DIFF;

        $this->assertThrows(
            FileOperationException::class,
            fn() => V4A::applyFiles($patch, $this->baseDir),
            'file does not exist'
        );

        $this->assertFalse(\file_exists($this->path('missing-delete.txt')));
    }

    public function testUpdateMissingFileThrows(): void
    {
        $patch = <<<'DIFF'
*** Update File: missing-update.txt
@@
-a
+b
DIFF;

        $this->assertThrows(
            FileOperationException::class,
            fn() => V4A::applyFiles($patch, $this->baseDir),
            'file does not exist'
        );

        $this->assertFalse(\file_exists($this->path('missing-update.txt')));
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

    public function testMoveMarkerOnDeleteSectionThrows(): void
    {
        $patch = <<<'DIFF'
*** Delete File: delete-with-move.txt
*** Move to: target.txt
*** Add File: after-move.txt
+content
DIFF;

        $this->assertThrows(
            DiffSyntaxException::class,
            fn() => V4A::applyFiles($patch, $this->baseDir),
            'move marker'
        );
    }

    public function testMoveMarkerWithoutTargetThrows(): void
    {
        $patch = <<<'DIFF'
*** Update File: any.txt
*** Move to:
@@
-a
+b
DIFF;

        $this->assertThrows(
            DiffSyntaxException::class,
            fn() => V4A::applyFiles($patch, $this->baseDir),
            'move target path is missing'
        );
    }

    public function testConflictingMoveTargetsThrows(): void
    {
        $patch = <<<'DIFF'
*** Update File: conflicting.txt
*** Move to: first.txt
*** Move to: second.txt
@@
-a
+b
DIFF;

        $this->assertThrows(
            DiffSyntaxException::class,
            fn() => V4A::applyFiles($patch, $this->baseDir),
            'conflicting move targets'
        );
    }

    public function testAddFileRejectsInternalEmptyLine(): void
    {
        $patch = <<<'DIFF'
*** Add File: invalid-add.txt
+one

+two
DIFF;

        $this->assertThrows(
            DiffSyntaxException::class,
            fn() => V4A::applyFiles($patch, $this->baseDir),
            "expected '+' prefix"
        );

        $this->assertFalse(\file_exists($this->path('invalid-add.txt')));
    }

    public function testDeleteFileIgnoresBody(): void
    {
        $this->write('delete-with-body.txt', 'content');

        $patch = <<<'DIFF'
*** Delete File: delete-with-body.txt
-ignored
+also ignored
DIFF;

        V4A::applyFiles($patch, $this->baseDir);

        $this->assertFalse(\file_exists($this->path('delete-with-body.txt')));
    }

    public function testWhitespacePaddedFileHeaders(): void
    {
        $patch = "  *** Begin Patch  \n  *** Add File: padded.txt  \n+content\n  *** End Patch  ";

        $result = V4A::applyFiles($patch, $this->baseDir);

        $this->assertCount(1, $result->files);
        $this->assertSame('content', \file_get_contents($this->path('padded.txt')));
    }

    public function testAbsolutePathsArePreserved(): void
    {
        $absolutePath = $this->path('absolute.txt');
        $patch = "*** Add File: {$absolutePath}\n+absolute";

        $result = V4A::applyFiles($patch, $this->baseDir);

        $this->assertSame('absolute', \file_get_contents($absolutePath));
        $this->assertCount(1, $result->files);
        $this->assertSame($absolutePath, $result->files[0]->sourcePath);
        $this->assertSame($absolutePath, $result->files[0]->targetPath);
    }

    public function testEmptyPatchReturnsNoFiles(): void
    {
        $result = V4A::applyFiles('', $this->baseDir);

        $this->assertSame([], $result->files);
        $this->assertSame('', $result->diff);
        $this->assertSame($this->baseDir, $result->basePath);
        $this->assertFalse($result->dryRun);
    }

    public function testEmptyBasePathIsReportedAsDot(): void
    {
        $result = V4A::applyFiles('', '');

        $this->assertSame([], $result->files);
        $this->assertSame('.', $result->basePath);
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
}