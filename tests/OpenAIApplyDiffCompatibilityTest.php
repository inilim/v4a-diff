<?php

declare(strict_types=1);

namespace Inilim\Test;

use Inilim\V4A\ApplyMode;
use Inilim\V4A\Exception\DiffSyntaxException;
use Inilim\V4A\V4A;
use Inilim\Test\Support\V4ATestCase;

final class OpenAIApplyDiffCompatibilityTest extends V4ATestCase
{
    public function testAppliesAddedLinesToEmptyInputViaFloatingHunk(): void
    {
        $diff = ['@@', '+hello', '+world'];

        $result = V4A::apply('', \implode("\n", $diff));

        $this->assertSame("hello\nworld\n", $result->text);
    }

    public function testAppliesPlusPrefixedContentForCreateMode(): void
    {
        $diff = ['+hello', '+world', '+'];

        $result = V4A::apply('', \implode("\n", $diff), ApplyMode::CREATE);

        $this->assertSame("hello\nworld\n", $result->text);
    }

    public function testRejectsCreateDiffWithoutPlusPrefixes(): void
    {
        $diff = ['line1', 'line2'];

        $this->assertThrows(
            DiffSyntaxException::class,
            static fn() => V4A::apply('', \implode("\n", $diff), ApplyMode::CREATE)
        );
    }

    public function testAppliesFloatingHunkWithoutMarkerOrLineNumbers(): void
    {
        $input = ['- Milk', '- Bread', '- Eggs', '- Apples', '- Coffee'];
        $diff = [
            '@@',
            ' - Milk',
            ' - Bread',
            ' - Eggs',
            '-- Apples',
            '-- Coffee',
            '+- [x] Apples',
            '+- [x] Coffee',
        ];

        $result = V4A::apply(\implode("\n", $input), \implode("\n", $diff));

        $this->assertSame(
            \implode("\n", ['- Milk', '- Bread', '- Eggs', '- [x] Apples', '- [x] Coffee']),
            $result->text
        );
    }

    public function testNormalizesCrlfSourceToLfOutput(): void
    {
        // The library intentionally normalizes line endings to LF. This diverges
        // from OpenAI's reference applyDiff, which preserves CRLF byte-for-byte,
        // but matches the project's documented line-ending invariant.
        $cases = [
            [
                'insertion',
                "alpha\r\nbeta\r\n",
                "@@\n alpha\n+inserted\n beta",
                "alpha\ninserted\nbeta\n",
            ],
            [
                'replacement',
                "alpha\r\nbeta\r\n",
                "@@\n alpha\n-beta\n+gamma",
                "alpha\ngamma\n",
            ],
            [
                'EOF insertion without a final newline',
                "alpha\r\nbeta",
                "@@\n alpha\n beta\n+inserted",
                "alpha\nbeta\ninserted",
            ],
            [
                'EOF replacement without a final newline',
                "alpha\r\nbeta",
                "@@\n alpha\n-beta\n+gamma",
                "alpha\ngamma",
            ],
        ];

        foreach ($cases as [$name, $input, $diff, $expected]) {
            $this->assertSame($expected, V4A::apply($input, $diff)->text, $name);
        }
    }

    public function testNormalizesMixedLineEndings(): void
    {
        $input = "alpha\r\nbeta\ngamma";
        $diff = "@@\n alpha\r\n beta\n+inserted\n gamma";

        $this->assertSame(
            "alpha\nbeta\ninserted\ngamma",
            V4A::apply($input, $diff)->text
        );
    }

    public function testAppliesV4AReplacementsWithContext(): void
    {
        $input = \implode("\n", ['line1', 'line2', 'line3']) . "\n";
        $diff = \implode("\n", ['@@ line1', '-line2', '+updated', ' line3']);

        $result = V4A::apply($input, $diff);

        $this->assertSame(\implode("\n", ['line1', 'updated', 'line3']) . "\n", $result->text);
    }

    public function testAppliesV4ADeletions(): void
    {
        $input = \implode("\n", ['keep', 'remove me', 'stay']) . "\n";
        $diff = \implode("\n", ['@@ keep', '-remove me', ' stay']);

        $result = V4A::apply($input, $diff);

        $this->assertSame(\implode("\n", ['keep', 'stay']) . "\n", $result->text);
    }

    public function testAppendsEofHunksWithoutChangingTrailingNewlineState(): void
    {
        $diff = \implode("\n", ['@@', '+c', '*** End of File']);

        $this->assertSame("a\nb\nc\n", V4A::apply("a\nb\n", $diff)->text);
        $this->assertSame("a\nb\nc", V4A::apply("a\nb", $diff)->text);
    }

    public function testMatchesEofContextAtFinalOccurrenceAcrossMultipleHunks(): void
    {
        $input = "start\nx\nfoo\ny\nfoo\n";
        $diff = \implode("\n", [
            '@@',
            '-start',
            '+updated',
            '@@',
            ' foo',
            '+added',
            '*** End of File',
        ]);

        $result = V4A::apply($input, $diff);

        $this->assertSame("updated\nx\nfoo\ny\nfoo\nadded\n", $result->text);
    }

    public function testPreservesIntentionalBlankLineBeforeEofAppend(): void
    {
        $input = "a\n\n";
        $diff = \implode("\n", ['@@', '+b', '*** End of File']);

        $this->assertSame("a\n\nb\n", V4A::apply($input, $diff)->text);
    }

    public function testAppliesV4AContextMarkerDiffsForClassMethodRename(): void
    {
        $input = \implode("\n", [
            'class Foo:',
            '    def baz(self):',
            '        return f"foo {randint()}"',
            '',
            'def main():',
            '    foo = Foo()',
            '    print(foo.baz())',
        ]) . "\n";
        $diff = \implode("\n", [
            '@@ class Foo:',
            '-    def baz(self):',
            '+    def rand(self):',
            '        return f"foo {randint()}"',
            '@@ def main():',
            '     foo = Foo()',
            '-    print(foo.baz())',
            '+    print(foo.rand())',
        ]);

        $result = V4A::apply($input, $diff);

        $this->assertSame(
            \implode("\n", [
                'class Foo:',
                '    def rand(self):',
                '        return f"foo {randint()}"',
                '',
                'def main():',
                '    foo = Foo()',
                '    print(foo.rand())',
            ]) . "\n",
            $result->text
        );
    }

    public function testAppliesStackedAnchorsInSequence(): void
    {
        $input = \implode("\n", [
            'class BaseClass',
            '    def search():',
            '        pass',
            '',
            'class Subclass',
            '    def search():',
            '        pass',
        ]) . "\n";
        $diff = \implode("\n", [
            '@@ class BaseClass',
            '@@     def search():',
            '-        pass',
            '+        raise NotImplementedError()',
            '@@ class Subclass',
            '@@     def search():',
            '-        pass',
            '+        raise NotImplementedError()',
        ]);

        $result = V4A::apply($input, $diff);

        $this->assertSame(
            \implode("\n", [
                'class BaseClass',
                '    def search():',
                '        raise NotImplementedError()',
                '',
                'class Subclass',
                '    def search():',
                '        raise NotImplementedError()',
            ]) . "\n",
            $result->text
        );
    }

    public function testReusesPriorParentAnchorAcrossStackedHunks(): void
    {
        $input = \implode("\n", [
            'class Target',
            '    def first():',
            '        pass',
            '',
            '    def second():',
            '        pass',
        ]) . "\n";
        $diff = \implode("\n", [
            '@@ class Target',
            '@@     def first():',
            '-        pass',
            '+        return 1',
            '@@ class Target',
            '@@     def second():',
            '-        pass',
            '+        return 2',
        ]);

        $result = V4A::apply($input, $diff);

        $this->assertSame(
            \implode("\n", [
                'class Target',
                '    def first():',
                '        return 1',
                '',
                '    def second():',
                '        return 2',
            ]) . "\n",
            $result->text
        );
    }

    public function testUsesEachStackedAnchorToNarrowTarget(): void
    {
        $input = \implode("\n", [
            'class First',
            '    def target():',
            '        return 0',
            '',
            'class Second',
            '    def helper():',
            '        pass',
            '',
            '    def target():',
            '        pass',
        ]) . "\n";
        $diff = \implode("\n", [
            '@@ class Second',
            '@@     def target():',
            '-        pass',
            '+        return 1',
        ]);

        $result = V4A::apply($input, $diff);

        $this->assertSame(
            \implode("\n", [
                'class First',
                '    def target():',
                '        return 0',
                '',
                'class Second',
                '    def helper():',
                '        pass',
                '',
                '    def target():',
                '        return 1',
            ]) . "\n",
            $result->text
        );
    }

    public function testRejectsPartiallyMatchedStackedAnchors(): void
    {
        $input = \implode("\n", [
            'class Target',
            '    def helper():',
            '        pass',
            '',
            '    def desired():',
            '        return 1',
        ]) . "\n";
        $diff = \implode("\n", [
            '@@ class Target',
            '@@     def missing():',
            '-        pass',
            '+        return 99',
        ]);

        $this->assertThrows(
            DiffSyntaxException::class,
            static fn() => V4A::apply($input, $diff),
            'Invalid Anchor'
        );
    }

    public function testRejectsStackedDiffWhenFirstAnchorMissing(): void
    {
        $input = \implode("\n", [
            'class Wrong',
            '    def desired():',
            '        pass',
        ]) . "\n";
        $diff = \implode("\n", [
            '@@ class Target',
            '@@     def desired():',
            '-        pass',
            '+        return 99',
        ]);

        $this->assertThrows(
            DiffSyntaxException::class,
            static fn() => V4A::apply($input, $diff),
            'Invalid Anchor'
        );
    }

    public function testRejectsMissingAnchorFollowedByBareMarker(): void
    {
        $input = "a\nb\n";
        $diff = \implode("\n", ['@@ missing', '@@', '-b', '+B']);

        $this->assertThrows(
            DiffSyntaxException::class,
            static fn() => V4A::apply($input, $diff),
            'Invalid Anchor'
        );
    }

    public function testAcceptsTrailingBareAnchorInStack(): void
    {
        $input = "class Only\n    def run():\n        pass\n";
        $diff = \implode("\n", [
            '@@ class Only',
            '@@',
            '-        pass',
            '+        return 1',
        ]);

        $result = V4A::apply($input, $diff);

        $this->assertSame(
            "class Only\n    def run():\n        return 1\n",
            $result->text
        );
    }

    public function testTreatsLineNumberMarkersAsContextAnchors(): void
    {
        $input = "one\ntwo\n";
        $diff = \implode("\n", ['@@ -1,2 +1,2 @@', ' one', '-two', '+2']);

        $result = V4A::apply($input, $diff);

        $this->assertSame("one\n2\n", $result->text);
    }

    public function testThrowsOnContextMismatch(): void
    {
        $input = "one\ntwo\n";
        $diff = \implode("\n", ['@@ -1,2 +1,2 @@', ' x', '-two', '+2']);

        $this->assertThrows(
            DiffSyntaxException::class,
            static fn() => V4A::apply($input, $diff)
        );
    }
}