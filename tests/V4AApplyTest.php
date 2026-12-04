<?php

declare(strict_types=1);

namespace Inilim\Test;

use Inilim\V4A\ApplyMode;
use Inilim\V4A\DiffLineType;
use Inilim\V4A\V4A;
use Inilim\Test\Support\V4ATestCase;

final class V4AApplyTest extends V4ATestCase
{
    public function testAppliesMultiHunkDiff(): void
    {
        $source = "function add(a, b) {\n  return a - b\n}\nfunction sub(a, b) {\n  return a + b\n}";
        $diff = "@@ function add(\n function add(a, b) {\n-  return a - b\n+  return a + b\n }\n@@ function sub(\n function sub(a, b) {\n-  return a + b\n+  return a - b\n }";

        $result = V4A::apply($source, $diff);

        $this->assertSame(
            "function add(a, b) {\n  return a + b\n}\nfunction sub(a, b) {\n  return a - b\n}",
            $result->text
        );
    }

    public function testCreateModeDiffEntriesAreAllAddType(): void
    {
        $result = V4A::apply('', "+hello\n+world", ApplyMode::CREATE);

        $this->assertCount(2, $result->diff);
        $this->assertSame(DiffLineType::ADD, $result->diff[0]->type);
        $this->assertSame(DiffLineType::ADD, $result->diff[1]->type);
        $this->assertNull($result->diff[0]->oldLine);
        $this->assertNull($result->diff[1]->oldLine);
        $this->assertSame(1, $result->diff[0]->newLine);
        $this->assertSame(2, $result->diff[1]->newLine);
    }

    public function testCreatesFileWithEnvelopeStripped(): void
    {
        $result = V4A::apply(
            '',
            "*** Begin Patch\n*** Add File: /src/new.ts\n+const V = \"1.0\"\n+export default V\n*** End Patch",
            ApplyMode::CREATE
        );

        $this->assertSame("const V = \"1.0\"\nexport default V", $result->text);
    }

    public function testCreatesMultiLineFile(): void
    {
        $result = V4A::apply(
            '',
            "+import { foo } from \"bar\"\n+\n+export function main() {\n+  foo()\n+}",
            ApplyMode::CREATE
        );

        $this->assertSame(
            "import { foo } from \"bar\"\n\nexport function main() {\n  foo()\n}",
            $result->text
        );
    }

    public function testCreatesSingleLineFile(): void
    {
        $result = V4A::apply('', '+hello', ApplyMode::CREATE);

        $this->assertSame('hello', $result->text);
    }

    public function testDefaultModeWithExplicitParameter(): void
    {
        $result = V4A::apply(
            'const x = 1',
            "@@\n-const x = 1\n+const x = 2",
            ApplyMode::UPDATE
        );

        $this->assertSame('const x = 2', $result->text);
    }

    public function testDeleteModeMetadata(): void
    {
        $result = V4A::apply("aaa\nbbb\nccc", '', ApplyMode::DELETE);

        $this->assertSame('', $result->text);
        $this->assertSame("aaa\nbbb\nccc", $result->source);
        $this->assertSame(
            [
                ['type' => DiffLineType::DELETE, 'value' => 'aaa', 'oldLine' => 1, 'newLine' => null],
                ['type' => DiffLineType::DELETE, 'value' => 'bbb', 'oldLine' => 2, 'newLine' => null],
                ['type' => DiffLineType::DELETE, 'value' => 'ccc', 'oldLine' => 3, 'newLine' => null],
            ],
            $this->mapDiff($result->diff)
        );
    }

    public function testDeleteModeReturnsEmptyTextAndPreservesSource(): void
    {
        $source = "aaa\nbbb\nccc";
        $result = V4A::apply($source, '', ApplyMode::DELETE);

        $this->assertSame('', $result->text);
        $this->assertSame($source, $result->source);
    }

    public function testDeletesLineWithoutInserting(): void
    {
        $result = V4A::apply("aaa\nbbb\nccc", "@@\n aaa\n-bbb\n ccc");

        $this->assertSame("aaa\nccc", $result->text);
    }

    public function testDiffContainsCorrectLineTypesAndNumbers(): void
    {
        $result = V4A::apply("aaa\nbbb\nccc", "@@\n aaa\n-bbb\n+BBB\n ccc");

        $this->assertSame(
            [
                ['type' => DiffLineType::EQUAL, 'value' => 'aaa', 'oldLine' => 1, 'newLine' => 1],
                ['type' => DiffLineType::DELETE, 'value' => 'bbb', 'oldLine' => 2, 'newLine' => null],
                ['type' => DiffLineType::ADD, 'value' => 'BBB', 'oldLine' => null, 'newLine' => 2],
                ['type' => DiffLineType::EQUAL, 'value' => 'ccc', 'oldLine' => 3, 'newLine' => 3],
            ],
            $this->mapDiff($result->diff)
        );
    }

    public function testDiffHasCorrectValues(): void
    {
        $result = V4A::apply("aaa\nbbb\nccc", "@@\n aaa\n-bbb\n+BBB\n ccc");

        $this->assertSame('aaa', $result->diff[0]->value);
        $this->assertSame('bbb', $result->diff[1]->value);
        $this->assertSame('BBB', $result->diff[2]->value);
        $this->assertSame('ccc', $result->diff[3]->value);
    }

    public function testReplacesLineWithBareAnchor(): void
    {
        $result = V4A::apply(
            "function add(a, b) {\n  return a - b\n}",
            "@@\n function add(a, b) {\n-  return a - b\n+  return a + b\n }"
        );

        $this->assertSame("function add(a, b) {\n  return a + b\n}", $result->text);
    }

    public function testReplacesLineWithTextAnchor(): void
    {
        $source = "aaa\nfunction greet() {\n  return \"hi\"\n}\nbbb";
        $diff = "@@ function greet()\n function greet() {\n-  return \"hi\"\n+  return \"hello\"\n }";

        $result = V4A::apply($source, $diff);

        $this->assertSame(
            "aaa\nfunction greet() {\n  return \"hello\"\n}\nbbb",
            $result->text
        );
    }

    public function testInsertsNewLineWithoutDeleting(): void
    {
        $source = "function div(a, b) {\n  return a / b\n}";
        $diff = "@@ function div(\n function div(a, b) {\n+  if (b === 0) throw new Error(\"zero\")\n   return a / b\n }";

        $result = V4A::apply($source, $diff);

        $this->assertSame(
            "function div(a, b) {\n  if (b === 0) throw new Error(\"zero\")\n  return a / b\n}",
            $result->text
        );
    }

    public function testExpandsOneLineIntoMultiple(): void
    {
        $result = V4A::apply(
            "aaa\nbbb\nccc",
            "@@\n aaa\n-bbb\n+line1\n+line2\n+line3\n ccc"
        );

        $this->assertSame("aaa\nline1\nline2\nline3\nccc", $result->text);
    }

    public function testShrinksMultipleLinesIntoOne(): void
    {
        $result = V4A::apply(
            "aaa\nbbb\nccc\nddd\neee",
            "@@\n aaa\n-bbb\n-ccc\n-ddd\n+REPLACED\n eee"
        );

        $this->assertSame("aaa\nREPLACED\neee", $result->text);
    }

    public function testHandlesEndOfFileMarker(): void
    {
        $result = V4A::apply(
            "aaa\nbbb\nccc",
            "@@ bbb\n bbb\n-ccc\n+CCC\n*** End of File"
        );

        $this->assertSame("aaa\nbbb\nCCC", $result->text);
    }

    public function testHandlesUnifiedNumbersInAnchor(): void
    {
        $result = V4A::apply(
            "aaa\nbbb\nccc",
            "@@ -1,3 +1,3 @@\n aaa\n-bbb\n+BBB\n ccc"
        );

        $this->assertSame("aaa\nBBB\nccc", $result->text);
    }

    public function testMoveModeAppliesDiffSameAsUpdate(): void
    {
        $result = V4A::apply(
            "aaa\nbbb\nccc",
            "@@\n aaa\n-bbb\n+BBB\n ccc",
            ApplyMode::MOVE
        );

        $this->assertSame("aaa\nBBB\nccc", $result->text);
    }

    public function testMoveModePureRenameProducesAllEqualDiff(): void
    {
        $result = V4A::apply(
            "const x = 1\nconst y = 2",
            '*** Move to: /src/new-path.ts',
            ApplyMode::MOVE
        );

        $this->assertSame("const x = 1\nconst y = 2", $result->text);
        $this->assertCount(2, $result->diff);
        $this->assertSame(DiffLineType::EQUAL, $result->diff[0]->type);
        $this->assertSame(DiffLineType::EQUAL, $result->diff[1]->type);
    }

    public function testStripsBeginEndPatchEnvelope(): void
    {
        $result = V4A::apply(
            'const x = 1',
            "*** Begin Patch\n*** Update File: /f.ts\n@@\n-const x = 1\n+const x = 2\n*** End Patch"
        );

        $this->assertSame('const x = 2', $result->text);
    }

    public function testStripsMoveToMarker(): void
    {
        $result = V4A::apply(
            'const x = 1',
            "*** Begin Patch\n*** Update File: old.ts\n*** Move to: new.ts\n@@\n-const x = 1\n+const x = 2\n*** End Patch"
        );

        $this->assertSame('const x = 2', $result->text);
    }

    public function testStripsNoNewlineMarker(): void
    {
        $result = V4A::apply(
            'const z = 1',
            "@@\n-const z = 1\n+const z = 2\n\\ No newline at end of file"
        );

        $this->assertSame('const z = 2', $result->text);
    }

    public function testStripsUnifiedHeaders(): void
    {
        $result = V4A::apply(
            'const y = 1',
            "--- a/f.ts\n+++ b/f.ts\n@@\n-const y = 1\n+const y = 2"
        );

        $this->assertSame('const y = 2', $result->text);
    }

    public function testStripsBackslashUnifiedHeaders(): void
    {
        $result = V4A::apply(
            'const y = 1',
            "--- a\\f.ts\n+++ b\\f.ts\n@@\n-const y = 1\n+const y = 2"
        );

        $this->assertSame('const y = 2', $result->text);
    }

    public function testStripsWhitespacePaddedEnvelopeMarkers(): void
    {
        $diff = "  *** Begin Patch  \n  *** Update File: f.ts  \n@@\n-const x = 1\n+const x = 2\n  *** End Patch  ";

        $result = V4A::apply('const x = 1', $diff);

        $this->assertSame('const x = 2', $result->text);
    }

    public function testStripsTabPaddedEnvelopeMarkers(): void
    {
        $diff = "\t*** Begin Patch\t\n\t*** Update File: f.ts\t\n@@\n-aaa\n+bbb\n\t*** End Patch\t";

        $result = V4A::apply('aaa', $diff);

        $this->assertSame('bbb', $result->text);
    }

    public function testStripsWhitespacePaddedAddFile(): void
    {
        $diff = "  *** Begin Patch  \n  *** Add File: new.ts  \n+hello\n  *** End Patch  ";

        $result = V4A::apply('', $diff, ApplyMode::CREATE);

        $this->assertSame('hello', $result->text);
    }

    public function testStripsWhitespacePaddedDeleteFile(): void
    {
        $diff = "  *** Begin Patch  \n  *** Delete File: old.ts  \n@@\n-const x = 1\n+const x = 2\n  *** End Patch  ";

        $result = V4A::apply('const x = 1', $diff);

        $this->assertSame('const x = 2', $result->text);
    }

    public function testApplyStringAlias(): void
    {
        $result = V4A::applyString('a', "@@\n-a\n+b");

        $this->assertSame('b', $result->text);
    }

    public function testSourceIsNotMutatedByApply(): void
    {
        $source = "function hello() {\n  return \"hi\"\n}";

        $result = V4A::apply(
            $source,
            "@@\n function hello() {\n-  return \"hi\"\n+  return \"hello\"\n }"
        );

        $this->assertSame($source, $result->source);
        $this->assertNotSame($source, $result->text);
    }
}