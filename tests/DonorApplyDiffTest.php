<?php

declare(strict_types=1);

namespace Inilim\Test;

use Inilim\V4A\ApplyMode;
use Inilim\V4A\V4A;
use Inilim\Test\Support\V4ATestCase;

final class DonorApplyDiffTest extends V4ATestCase
{
    public function testCreatesFileWithEmptyLineBetweenContentLines(): void
    {
        $diff = "+line 1\n+\n+line 3";

        $result = V4A::apply('', $diff, ApplyMode::CREATE);

        $this->assertSame("line 1\n\nline 3", $result->text);
    }

    public function testCreatesEmptyResultFromSinglePlusLine(): void
    {
        $result = V4A::apply('', '+', ApplyMode::CREATE);

        $this->assertSame('', $result->text);
    }

    public function testAppliesMultipleInsertionsInOneChunk(): void
    {
        $input = "line 1\nline 2";
        $diff = " line 1\n+line 1a\n+line 1b\n line 2";

        $result = V4A::apply($input, $diff);

        $this->assertSame("line 1\nline 1a\nline 1b\nline 2", $result->text);
    }

    public function testAppliesUpdateWithMultibyteUtf8Characters(): void
    {
        $input = "Hello 🎉\n你好世界\ncafé\nend";
        $diff = " Hello 🎉\n-你好世界\n+你好宇宙\n café";

        $result = V4A::apply($input, $diff);

        $this->assertSame("Hello 🎉\n你好宇宙\ncafé\nend", $result->text);
    }

    public function testCreatesFileWithMultibyteUtf8Characters(): void
    {
        $diff = "+🚀 Rocket\n+日本語テスト\n+Ñoño";

        $result = V4A::apply('', $diff, ApplyMode::CREATE);

        $this->assertSame("🚀 Rocket\n日本語テスト\nÑoño", $result->text);
    }

    public function testAppliesDiffWithMultibyteAnchor(): void
    {
        $input = "header\n函数开始\nline A\nline B";
        $diff = "@@ 函数开始\n line A\n-line B\n+line B 修改";

        $result = V4A::apply($input, $diff);

        $this->assertSame("header\n函数开始\nline A\nline B 修改", $result->text);
    }
}