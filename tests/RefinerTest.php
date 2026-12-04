<?php

declare(strict_types=1);

namespace Inilim\Test;

use Inilim\V4A\DiffLineType;
use Inilim\V4A\Types\DiffLine;
use Inilim\V4A\V4A;
use Inilim\Test\Support\V4ATestCase;

final class RefinerTest extends V4ATestCase
{
    public function testAddBeforeDeleteStaysUntouched(): void
    {
        $refined = V4A::refine([
            new DiffLine(DiffLineType::ADD, 'a+b', null, 1),
            new DiffLine(DiffLineType::DELETE, 'a-b', 1, null),
        ]);

        $this->assertNull($refined[0]->segments);
        $this->assertNull($refined[1]->segments);
    }

    public function testBlockPairsDeleteAndAddByIndex(): void
    {
        $result = V4A::apply(
            "const b = 2\nconst c = 3",
            "@@\n-const b = 2\n-const c = 3\n+const b = 20\n+const c = 30"
        );

        $refined = V4A::refine($result->diff);

        $this->assertSame(
            [DiffLineType::DELETE, DiffLineType::DELETE, DiffLineType::ADD, DiffLineType::ADD],
            \array_map(static fn(DiffLine $line): string => $line->type, $refined)
        );
        $this->assertSame('const b = 20', $refined[2]->value);
        $this->assertSame(
            [
                ['type' => DiffLineType::EQUAL, 'value' => 'const b = 2'],
                ['type' => DiffLineType::ADD, 'value' => '0'],
            ],
            $this->mapSegments($refined[2]->segments)
        );
        $this->assertSame('const c = 30', $refined[3]->value);
        $this->assertSame(
            [
                ['type' => DiffLineType::EQUAL, 'value' => 'const c = 3'],
                ['type' => DiffLineType::ADD, 'value' => '0'],
            ],
            $this->mapSegments($refined[3]->segments)
        );
    }

    public function testBlockWithMoreAddsThanDeletesRefinesFirstPairOnly(): void
    {
        $refined = V4A::refine([
            new DiffLine(DiffLineType::DELETE, 'ab', 1, null),
            new DiffLine(DiffLineType::ADD, 'ac', null, 1),
            new DiffLine(DiffLineType::ADD, 'ad', null, 2),
        ]);

        $this->assertSame(
            [DiffLineType::DELETE, DiffLineType::ADD, DiffLineType::ADD],
            \array_map(static fn(DiffLine $line): string => $line->type, $refined)
        );
        $this->assertSame(
            [
                ['type' => DiffLineType::EQUAL, 'value' => 'a'],
                ['type' => DiffLineType::DELETE, 'value' => 'b'],
            ],
            $this->mapSegments($refined[0]->segments)
        );
        $this->assertSame(
            [
                ['type' => DiffLineType::EQUAL, 'value' => 'a'],
                ['type' => DiffLineType::ADD, 'value' => 'c'],
            ],
            $this->mapSegments($refined[1]->segments)
        );
        $this->assertNull($refined[2]->segments);
    }

    public function testEmptyDiffReturnsEmptyArray(): void
    {
        $this->assertSame([], V4A::refine([]));
    }

    public function testHandlesUnicodeGraphemesSafely(): void
    {
        $result = V4A::apply(
            "hi \u{1F600}",
            "@@\n-hi \u{1F600}\n+hi \u{1F603}"
        );

        $refined = V4A::refine($result->diff);

        $this->assertSame(
            [
                ['type' => DiffLineType::EQUAL, 'value' => 'hi '],
                ['type' => DiffLineType::ADD, 'value' => "\u{1F603}"],
            ],
            $this->mapSegments($refined[1]->segments)
        );
    }

    public function testCombiningMarkTreatedAsSingleGrapheme(): void
    {
        $decomposed = "e\u{0301}";
        $result = V4A::apply('cafe', "@@\n-cafe\n+caf{$decomposed}");
        $refined = V4A::refine($result->diff);

        $this->assertSame(
            [
                ['type' => DiffLineType::EQUAL, 'value' => 'caf'],
                ['type' => DiffLineType::ADD, 'value' => $decomposed],
            ],
            $this->mapSegments($refined[1]->segments)
        );
    }

    public function testEmojiGraphemeStaysIntact(): void
    {
        $result = V4A::apply('x="a"', "@@\n-x=\"a\"\n+x=\"a\u{1F44D}\"");
        $refined = V4A::refine($result->diff);

        $this->assertSame(
            [
                ['type' => DiffLineType::EQUAL, 'value' => 'x="a'],
                ['type' => DiffLineType::ADD, 'value' => "\u{1F44D}"],
                ['type' => DiffLineType::EQUAL, 'value' => '"'],
            ],
            $this->mapSegments($refined[1]->segments)
        );
    }

    public function testLeavesEqualLinesUntouched(): void
    {
        $result = V4A::apply("aaa\nbbb\nccc", "@@\n aaa\n-bbb\n+BBB\n ccc");
        $refined = V4A::refine($result->diff);

        $this->assertNull($refined[0]->segments);
        $this->assertNull($refined[3]->segments);
    }

    public function testLeavesUnpairedDeleteUntouched(): void
    {
        $result = V4A::apply("aaa\nbbb\nccc", "@@\n aaa\n-bbb\n ccc");
        $refined = V4A::refine($result->diff);

        $this->assertSame(DiffLineType::DELETE, $refined[1]->type);
        $this->assertNull($refined[1]->segments);
    }

    public function testLeavesUnpairedInsertUntouched(): void
    {
        $result = V4A::apply("aaa\nccc", "@@\n aaa\n+bbb\n ccc");
        $refined = V4A::refine($result->diff);

        $this->assertSame(DiffLineType::ADD, $refined[1]->type);
        $this->assertNull($refined[1]->segments);
    }

    public function testNonArrayInputReturnsEmptyArray(): void
    {
        $this->assertSame([], V4A::refine(null));
        $this->assertSame([], V4A::refine('not an array'));
    }

    public function testNonDiffLineValuesPassThrough(): void
    {
        $input = ['a', 123, null];

        $this->assertSame($input, V4A::refine($input));
    }

    public function testPreservesLineCountAndLineNumbers(): void
    {
        $result = V4A::apply("aaa\nbbb\nccc", "@@\n aaa\n-bbb\n+BBB\n ccc");
        $refined = V4A::refine($result->diff);

        $this->assertCount(\count($result->diff), $refined);
        $this->assertSame(2, $refined[1]->oldLine);
        $this->assertSame(2, $refined[2]->newLine);
    }

    public function testSegmentsPureDeletionWithinLine(): void
    {
        $result = V4A::apply('axb', "@@\n-axb\n+ab");
        $refined = V4A::refine($result->diff);

        $this->assertSame(
            [
                ['type' => DiffLineType::EQUAL, 'value' => 'a'],
                ['type' => DiffLineType::DELETE, 'value' => 'x'],
                ['type' => DiffLineType::EQUAL, 'value' => 'b'],
            ],
            $this->mapSegments($refined[0]->segments)
        );
    }

    public function testSegmentsPureInsertionWithinLine(): void
    {
        $result = V4A::apply('ab', "@@\n-ab\n+axb");
        $refined = V4A::refine($result->diff);

        $this->assertSame(
            [
                ['type' => DiffLineType::EQUAL, 'value' => 'a'],
                ['type' => DiffLineType::ADD, 'value' => 'x'],
                ['type' => DiffLineType::EQUAL, 'value' => 'b'],
            ],
            $this->mapSegments($refined[1]->segments)
        );
    }

    public function testSegmentsSingleCharChangeOnDeleteLine(): void
    {
        $result = V4A::apply('return a - b', "@@\n-return a - b\n+return a + b");
        $refined = V4A::refine($result->diff);

        $this->assertSame(DiffLineType::DELETE, $refined[0]->type);
        $this->assertSame(
            [
                ['type' => DiffLineType::EQUAL, 'value' => 'return a '],
                ['type' => DiffLineType::DELETE, 'value' => '-'],
                ['type' => DiffLineType::EQUAL, 'value' => ' b'],
            ],
            $this->mapSegments($refined[0]->segments)
        );
    }

    public function testSegmentsSingleCharChangeOnAddLine(): void
    {
        $result = V4A::apply('return a - b', "@@\n-return a - b\n+return a + b");
        $refined = V4A::refine($result->diff);

        $this->assertSame(DiffLineType::ADD, $refined[1]->type);
        $this->assertSame(
            [
                ['type' => DiffLineType::EQUAL, 'value' => 'return a '],
                ['type' => DiffLineType::ADD, 'value' => '+'],
                ['type' => DiffLineType::EQUAL, 'value' => ' b'],
            ],
            $this->mapSegments($refined[1]->segments)
        );
    }

    public function testTrimsSharedPrefixAndSuffixAroundSmallEdit(): void
    {
        $prefix = \str_repeat('a', 20000);
        $old = $prefix . '=1;';
        $new = $prefix . '=2;';

        $refined = V4A::refine(V4A::apply($old, "@@\n-{$old}\n+{$new}")->diff);

        $this->assertSame(
            [
                ['type' => DiffLineType::EQUAL, 'value' => $prefix . '='],
                ['type' => DiffLineType::ADD, 'value' => '2'],
                ['type' => DiffLineType::EQUAL, 'value' => ';'],
            ],
            $this->mapSegments($refined[1]->segments)
        );
    }

    public function testMultiPairUsesCommonSuffix(): void
    {
        $refined = V4A::refine(
            V4A::apply(
                "a1\na2\na3",
                "@@\n-a1\n-a2\n-a3\n+b1\n+b2\n+b3"
            )->diff
        );

        $this->assertSame(
            [
                ['type' => DiffLineType::DELETE, 'value' => 'a'],
                ['type' => DiffLineType::EQUAL, 'value' => '1'],
            ],
            $this->mapSegments($refined[0]->segments)
        );
        $this->assertSame(
            [
                ['type' => DiffLineType::ADD, 'value' => 'b'],
                ['type' => DiffLineType::EQUAL, 'value' => '1'],
            ],
            $this->mapSegments($refined[3]->segments)
        );
    }

    public function testNoCommonCharactersYieldsFullDeleteAndAddSegments(): void
    {
        $refined = V4A::refine(V4A::apply('xxx', "@@\n-xxx\n+yyy")->diff);

        $this->assertSame(
            [['type' => DiffLineType::DELETE, 'value' => 'xxx']],
            $this->mapSegments($refined[0]->segments)
        );
        $this->assertSame(
            [['type' => DiffLineType::ADD, 'value' => 'yyy']],
            $this->mapSegments($refined[1]->segments)
        );
    }

    public function testRefiningTwiceEqualsRefiningOnce(): void
    {
        $once = V4A::refine(
            V4A::apply('hello world', "@@\n-hello world\n+hello there")->diff
        );
        $twice = V4A::refine($once);

        $this->assertEquals($once, $twice);
    }

    public function testRegionalIndicatorFlagEmojiStaysAtomic(): void
    {
        $flag = "\u{1F1EE}\u{1F1E9}";
        $refined = V4A::refine(
            V4A::apply('country=x', "@@\n-country=x\n+country={$flag}")->diff
        );

        $this->assertSame(
            [
                ['type' => DiffLineType::EQUAL, 'value' => 'country='],
                ['type' => DiffLineType::ADD, 'value' => $flag],
            ],
            $this->mapSegments($refined[1]->segments)
        );
    }

    public function testUnequalLengthPairDetectsTrailingDelete(): void
    {
        $refined = V4A::refine(V4A::apply('hello world', "@@\n-hello world\n+hello")->diff);

        $this->assertSame(
            [
                ['type' => DiffLineType::EQUAL, 'value' => 'hello'],
                ['type' => DiffLineType::DELETE, 'value' => ' world'],
            ],
            $this->mapSegments($refined[0]->segments)
        );
        $this->assertSame(
            [['type' => DiffLineType::EQUAL, 'value' => 'hello']],
            $this->mapSegments($refined[1]->segments)
        );
    }

    public function testUnpairedExtraDeletePassesThroughWithoutSegments(): void
    {
        $refined = V4A::refine(
            V4A::apply("x\ny\nz", "@@\n-x\n-y\n+M\n z")->diff
        );

        $this->assertNull($refined[1]->segments);
    }

    public function testZeroWidthJoinerFamilyEmojiStaysAtomic(): void
    {
        $family = "\u{1F468}\u{200D}\u{1F469}\u{200D}\u{1F467}";
        $refined = V4A::refine(V4A::apply('a', "@@\n-a\n+{$family}")->diff);

        $this->assertSame(
            [['type' => DiffLineType::ADD, 'value' => $family]],
            $this->mapSegments($refined[1]->segments)
        );
    }
}