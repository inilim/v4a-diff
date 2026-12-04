<?php

declare(strict_types=1);

namespace Inilim\Test;

use Inilim\V4A\ApplyMode;
use Inilim\V4A\Exception\DiffSyntaxException;
use Inilim\V4A\V4A;
use Inilim\Test\Support\V4ATestCase;

final class StringApiCoverageTest extends V4ATestCase
{
    public function testCreateModeTreatsNullDiffAsEmptyPatch(): void
    {
        $result = V4A::apply('source', null, ApplyMode::CREATE);

        $this->assertSame('', $result->text);
        $this->assertSame([], $result->diff);
        $this->assertSame('source', $result->source);
    }

    public function testCreateModeRejectsRawEmptyLine(): void
    {
        $this->assertThrows(
            DiffSyntaxException::class,
            static fn() => V4A::apply('', "+one\n\n+two", ApplyMode::CREATE),
            "expected '+' prefix"
        );
    }

    public function testSingleSourceUpdateDiscardsAddFileHeader(): void
    {
        $result = V4A::apply('a', "*** Add File: ignored.txt\n@@\n-a\n+b");

        $this->assertSame('b', $result->text);
    }

    public function testSingleSourceUpdateDiscardsDeleteFileHeader(): void
    {
        $result = V4A::apply('a', "*** Delete File: ignored.txt\n@@\n-a\n+b");

        $this->assertSame('b', $result->text);
    }

    public function testApplyAcceptsStringModeNames(): void
    {
        $update = V4A::apply('a', "@@\n-a\n+b", 'update');
        $create = V4A::apply('', '+x', 'create');
        $delete = V4A::apply('a', '', 'delete');
        $move = V4A::apply('a', "@@\n-a\n+b", 'move');

        $this->assertSame('b', $update->text);
        $this->assertSame('x', $create->text);
        $this->assertSame('', $delete->text);
        $this->assertSame('b', $move->text);
    }
}