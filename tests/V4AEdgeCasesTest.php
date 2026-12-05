<?php

declare(strict_types=1);

namespace Inilim\Test;

use Inilim\V4A\ApplyMode;
use Inilim\V4A\DiffLineType;
use Inilim\V4A\Exception\DiffSyntaxException;
use Inilim\V4A\V4A;
use Inilim\Test\Support\V4ATestCase;

final class V4AEdgeCasesTest extends V4ATestCase
{
    public function testCrlfInsideDiffNormalizes(): void
    {
        $result = V4A::apply("a\nb", "@@\r\n a\r\n-b\r\n+B");

        $this->assertSame("a\nB", $result->text);
    }

    public function testAddBeforeDeleteNormalizesToDeleteThenAdd(): void
    {
        $result = V4A::apply("a\nb\nc", "@@\n a\n+INS\n-b\n c");

        $this->assertSame("a\nINS\nc", $result->text);
        $this->assertSame(
            [
                ['type' => DiffLineType::EQUAL, 'value' => 'a', 'oldLine' => 1, 'newLine' => 1],
                ['type' => DiffLineType::DELETE, 'value' => 'b', 'oldLine' => 2, 'newLine' => null],
                ['type' => DiffLineType::ADD, 'value' => 'INS', 'oldLine' => null, 'newLine' => 2],
                ['type' => DiffLineType::EQUAL, 'value' => 'c', 'oldLine' => 3, 'newLine' => 3],
            ],
            $this->mapDiff($result->diff)
        );
    }

    public function testAddBlankLine(): void
    {
        $result = V4A::apply("a\nb", "@@\n a\n+\n b");

        $this->assertSame("a\n\nb", $result->text);
    }

    public function testAddedContentWithCombiningMarkPreserved(): void
    {
        $decomposed = "e\u{0301}";

        $result = V4A::apply('x', "@@\n-x\n+{$decomposed}");

        $this->assertSame($decomposed, $result->text);
    }

    public function testAddedLinePreservesLeadingSpace(): void
    {
        $result = V4A::apply("a\nb", "@@\n a\n+ indented\n b");

        $this->assertSame("a\n indented\nb", $result->text);
    }

    public function testUnicodeInAddedContentPreserved(): void
    {
        $result = V4A::apply('plain', "@@\n-plain\n+smart \u{201C}quote\u{201D}");

        $this->assertSame("smart \u{201C}quote\u{201D}", $result->text);
    }

    public function testAllMappedDashVariantsNormalize(): void
    {
        $dashes = [
            "\u{2010}",
            "\u{2011}",
            "\u{2012}",
            "\u{2013}",
            "\u{2014}",
            "\u{2015}",
            "\u{2212}",
            "\u{FF0D}",
        ];

        foreach ($dashes as $dash) {
            $result = V4A::apply("a{$dash}b", "@@\n-a-b\n+ok");

            $this->assertSame('ok', $result->text);
        }
    }

    public function testAllMappedDoubleQuoteVariantsNormalize(): void
    {
        $quotes = ["\u{201C}", "\u{201D}", "\u{201E}", "\u{201F}", "\u{FF02}"];

        foreach ($quotes as $quote) {
            $result = V4A::apply("x{$quote}y", "@@\n-x\"y\n+ok");

            $this->assertSame('ok', $result->text);
        }
    }

    public function testAllMappedSingleQuoteVariantsNormalize(): void
    {
        $quotes = ["\u{2018}", "\u{2019}", "\u{201A}", "\u{201B}", "\u{02BC}", "\u{FF07}"];

        foreach ($quotes as $quote) {
            $result = V4A::apply("x{$quote}y", "@@\n-x'y\n+ok");

            $this->assertSame('ok', $result->text);
        }
    }

    public function testAllMappedSpaceVariantsNormalize(): void
    {
        $spaces = [
            "\u{00A0}",
            "\u{2002}",
            "\u{2003}",
            "\u{2004}",
            "\u{2005}",
            "\u{2006}",
            "\u{2007}",
            "\u{2008}",
            "\u{2009}",
            "\u{200A}",
            "\u{202F}",
            "\u{205F}",
            "\u{3000}",
        ];

        foreach ($spaces as $space) {
            $result = V4A::apply("a{$space}b", "@@\n-a b\n+ok");

            $this->assertSame('ok', $result->text);
        }
    }

    public function testRepeatedAnchorWithoutDistinctiveContextEditsFirstOccurrence(): void
    {
        $source = "const tips = x()\ndoA()\nconst tips = x()\ndoB()";
        $diff = "@@ const tips = x()\n-const tips = x()\n+const tips = x().sort()";

        $result = V4A::apply($source, $diff);

        $this->assertSame(
            "const tips = x().sort()\ndoA()\nconst tips = x()\ndoB()",
            $result->text
        );
    }

    public function testAnchorResolvesThroughUnicodeNormalization(): void
    {
        $source = "call(\u{201C}arg\u{201D})\nx";
        $diff = "@@ call(\"arg\")\n call(\"arg\")\n-x\n+X";

        $result = V4A::apply($source, $diff);

        $this->assertSame("call(\u{201C}arg\u{201D})\nX", $result->text);
    }

    public function testAnchorWithTrailingWhitespaceOnlyIsTreatedAsBare(): void
    {
        $result = V4A::apply("x\ny", "@@   \n x\n-y\n+Y");

        $this->assertSame("x\nY", $result->text);
    }

    public function testAnchorWithNoHunkBodyThrows(): void
    {
        $this->assertThrows(
            DiffSyntaxException::class,
            static fn() => V4A::apply("a\nb", '@@ a')
        );
    }

    public function testBackwardReanchoringThrows(): void
    {
        $source = "x\n1\ny\n2\nz";
        $diff = "@@ x\n x\n-1\n+A\n y\n@@ y\n y\n-2\n+B\n z";

        $this->assertThrows(
            DiffSyntaxException::class,
            static fn() => V4A::apply($source, $diff)
        );
    }

    public function testBareTripleStarMarkerRejected(): void
    {
        $this->assertThrows(
            DiffSyntaxException::class,
            static fn() => V4A::apply("a\nb", "@@\n a\n-b\n+B\n***"),
            'unexpected line'
        );
    }

    public function testBlankContextLineMatches(): void
    {
        $result = V4A::apply("a\n\nb", "@@\n a\n \n-b\n+B");

        $this->assertSame("a\n\nB", $result->text);
    }

    public function testBulkAddThenBulkDelete(): void
    {
        $result = V4A::apply("a\nb\nc\nd", "@@\n a\n+1\n+2\n+3\n-b\n-c\n-d");

        $this->assertSame("a\n1\n2\n3", $result->text);
    }

    public function testCarriageReturnOnlyIsSingleLine(): void
    {
        $result = V4A::apply("a\rb", "@@\n-a\rb\n+X");

        $this->assertSame('X', $result->text);
    }

    public function testCollapsesInternalWhitespaceInContext(): void
    {
        $result = V4A::apply("foo(  a,  b )\ntail", "@@\n foo( a, b )\n-tail\n+TAIL");

        $this->assertSame("foo(  a,  b )\nTAIL", $result->text);
    }

    public function testContextContainingAtAtTreatedAsContent(): void
    {
        $result = V4A::apply("@@ real\nx", "@@\n @@ real\n-x\n+X");

        $this->assertSame("@@ real\nX", $result->text);
    }

    public function testContextResemblingMarkerProtectedBySpacePrefix(): void
    {
        $result = V4A::apply(
            "*** not a marker\ntail",
            "@@\n *** not a marker\n-tail\n+TAIL"
        );

        $this->assertSame("*** not a marker\nTAIL", $result->text);
    }

    public function testContextResolvesThroughFullTrim(): void
    {
        $result = V4A::apply("  padded  \ntail", "@@\n-  padded  \n+clean\n  tail  ");

        $this->assertSame("clean\ntail", $result->text);
    }

    public function testCreateHandlesCrlfInDiff(): void
    {
        $result = V4A::apply('', "+a\r\n+b\r\n+c", ApplyMode::CREATE);

        $this->assertSame("a\nb\nc", $result->text);
    }

    public function testCreateKeepsMarkerLikeContentLiteral(): void
    {
        $result = V4A::apply('', "+*** Begin Patch\n+content", ApplyMode::CREATE);

        $this->assertSame("*** Begin Patch\ncontent", $result->text);
    }

    public function testCreatePreservesTrailingBlankLines(): void
    {
        $result = V4A::apply('', "+a\n+\n+", ApplyMode::CREATE);

        $this->assertSame("a\n\n", $result->text);
    }

    public function testCreateRejectsBareAnchor(): void
    {
        $this->assertThrows(
            DiffSyntaxException::class,
            static fn() => V4A::apply('', "@@\n+x", ApplyMode::CREATE),
            "expected '+' prefix"
        );
    }

    public function testCreateRejectsNonPlusPrefix(): void
    {
        $this->assertThrows(
            DiffSyntaxException::class,
            static fn() => V4A::apply('', "+ok\n-bad", ApplyMode::CREATE)
        );
    }

    public function testCurlyApostropheAnchorNormalizes(): void
    {
        $result = V4A::apply("it\u{2019}s here", "@@\n-it's here\n+it is here");

        $this->assertSame('it is here', $result->text);
    }

    public function testDeleteBlankLine(): void
    {
        $result = V4A::apply("a\n\nb", "@@\n a\n-\n b");

        $this->assertSame("a\nb", $result->text);
    }

    public function testDeleteContentMismatchThrows(): void
    {
        $this->assertThrows(
            DiffSyntaxException::class,
            static fn() => V4A::apply("actual line\nnext", "@@\n-wrong line\n+new\n next")
        );
    }

    public function testDeleteLineStartingWithPlusPrefix(): void
    {
        $result = V4A::apply("+special\ntail", "@@\n-+special\n+normal\n tail");

        $this->assertSame("normal\ntail", $result->text);
    }

    public function testDeleteLineStartingWithAtSign(): void
    {
        $result = V4A::apply("@decorator\ntail", "@@\n-@decorator\n+@new\n tail");

        $this->assertSame("@new\ntail", $result->text);
    }

    public function testDeleteEveryLineViaEndOfFile(): void
    {
        $result = V4A::apply("a\nb\nc", "@@\n-a\n-b\n-c\n*** End of File");

        $this->assertSame('', $result->text);
    }

    public function testDeleteModeIgnoresMalformedDiff(): void
    {
        $result = V4A::apply("a\nb", "GARBAGE\n???not a patch", ApplyMode::DELETE);

        $this->assertSame('', $result->text);
        $this->assertCount(2, $result->diff);
    }

    public function testDeleteModeNormalizesCrlf(): void
    {
        $result = V4A::apply("a\r\nb\r\nc", 'ignored', ApplyMode::DELETE);

        $this->assertCount(3, $result->diff);
        $this->assertSame("a\nb\nc", $result->source);
    }

    public function testDeleteModeOnEmptyStringSource(): void
    {
        $result = V4A::apply('', '', ApplyMode::DELETE);

        $this->assertSame('', $result->text);
        $this->assertCount(1, $result->diff);
    }

    public function testDeleteOnlyLineYieldsEmpty(): void
    {
        $this->assertSame('', V4A::apply('gone', "@@\n-gone\n+")->text);
        $this->assertSame('', V4A::apply('gone', "@@\n-gone")->text);
    }

    public function testEllipsisAnchorNormalizes(): void
    {
        $result = V4A::apply("wait\u{2026}", "@@\n-wait...\n+done");

        $this->assertSame('done', $result->text);
    }

    public function testEmDashAnchorNormalizes(): void
    {
        $result = V4A::apply("a\u{2014}b", "@@\n-a-b\n+ab");

        $this->assertSame('ab', $result->text);
    }

    public function testEmptyCreateYieldsEmptyTextAndDiff(): void
    {
        $result = V4A::apply('', '', ApplyMode::CREATE);

        $this->assertSame('', $result->text);
        $this->assertSame([], $result->diff);
    }

    public function testEmptyDiffIsIdentity(): void
    {
        $result = V4A::apply("a\nb", '', ApplyMode::UPDATE);

        $this->assertSame("a\nb", $result->text);
    }

    public function testConsecutiveAnchorsAreTreatedAsStack(): void
    {
        $result = V4A::apply("a\nb", "@@ a\n@@ b\n-b\n+B");

        $this->assertSame("a\nB", $result->text);
    }

    public function testEndOfFileContextLongerThanFileThrows(): void
    {
        $this->assertThrows(
            DiffSyntaxException::class,
            static fn() => V4A::apply('a', "@@\n a\n b\n c\n*** End of File")
        );
    }

    public function testEndOfFileContextNormalizesUnicode(): void
    {
        $result = V4A::apply(
            "line \u{201C}q\u{201D}",
            "@@\n-line \"q\"\n+done\n*** End of File"
        );

        $this->assertSame('done', $result->text);
    }

    public function testEndOfFileExactTailAppends(): void
    {
        $result = V4A::apply(
            "a\nb\nc",
            "@@\n b\n c\n+d\n*** End of File"
        );

        $this->assertSame("a\nb\nc\nd", $result->text);
    }

    public function testEndOfFileFallsBackToMiddle(): void
    {
        $result = V4A::apply(
            "target\nafter\nmore",
            "@@\n-target\n+TARGET\n*** End of File"
        );

        $this->assertSame("TARGET\nafter\nmore", $result->text);
    }

    public function testEndPatchTerminatorAfterHunk(): void
    {
        $result = V4A::apply("a\nb", "@@\n a\n-b\n+B\n*** End Patch");

        $this->assertSame("a\nB", $result->text);
    }

    public function testForwardAnchorAcrossHunks(): void
    {
        $source = "x\n1\ny\n2\nz";
        $diff = "@@ x\n x\n-1\n+A\n y\n@@ 2\n 2\n-z\n+B";

        $result = V4A::apply($source, $diff);

        $this->assertSame("x\nA\ny\n2\nB", $result->text);
    }

    public function testLeadingEmptyLinesBeforeBareAnchorStripped(): void
    {
        $result = V4A::apply("a\nb", "\n\n@@\n a\n-b\n+B");

        $this->assertSame("a\nB", $result->text);
    }

    public function testLeadingEmptyLinesBeforeEnvelopeStripped(): void
    {
        $result = V4A::apply(
            'x',
            "\n\n*** Begin Patch\n@@\n-x\n+y\n*** End Patch"
        );

        $this->assertSame('y', $result->text);
    }

    public function testMatcherAppliesNfcNormalization(): void
    {
        if (!\class_exists(\Normalizer::class)) {
            $this->markTestSkipped('intl extension is required for NFC normalization');
        }

        $precomposed = "\u{00E9}";
        $decomposed = "e\u{0301}";

        $result = V4A::apply(
            "{$precomposed}\ntail",
            "@@\n-{$decomposed}\n+ok\n tail"
        );

        $this->assertSame("ok\ntail", $result->text);
    }

    public function testMixedLineEndingsAreNormalizedToLf(): void
    {
        $result = V4A::apply("a\r\nb\nc", "@@\n a\n-b\n+B\n c");

        $this->assertSame("a\nB\nc", $result->text);
        $this->assertSame("a\nb\nc", $result->source);
    }

    public function testMoveModeWithEndOfFileEdit(): void
    {
        $result = V4A::apply(
            "a\nb\nc",
            "*** Move to: /x\n@@\n b\n-c\n+C\n*** End of File",
            ApplyMode::MOVE
        );

        $this->assertSame("a\nb\nC", $result->text);
    }

    public function testMoveWithinBeginEndPatchEnvelope(): void
    {
        $result = V4A::apply(
            "a\nb",
            "*** Begin Patch\n*** Move to: /new\n@@\n a\n-b\n+B\n*** End Patch",
            ApplyMode::MOVE
        );

        $this->assertSame("a\nB", $result->text);
    }

    public function testNonStringSourceThrowsTypeError(): void
    {
        $this->assertThrows(
            \TypeError::class,
            static fn() => V4A::apply(123, "@@\n-x\n+y")
        );
    }

    public function testNonexistentAnchorIgnoredWhenContextMatches(): void
    {
        $result = V4A::apply(
            "a\nb\nc",
            "@@ NONEXISTENT\n a\n-b\n+B\n c"
        );

        $this->assertSame("a\nB\nc", $result->text);
    }

    public function testNonexistentAnchorWithUnmatchedContextThrows(): void
    {
        $this->assertThrows(
            DiffSyntaxException::class,
            static fn() => V4A::apply(
                "a\nb\nc",
                "@@ NONEXISTENT\n zzz\n-b\n+B"
            ),
            'unmatched context'
        );
    }

    public function testNullDiffIsIdentity(): void
    {
        $result = V4A::apply('x', null, ApplyMode::UPDATE);

        $this->assertSame('x', $result->text);
    }

    public function testNullSourceCoercesThenAddPreservesEmptyLine(): void
    {
        $result = V4A::apply(null, "@@\n+HEAD", ApplyMode::UPDATE);

        $this->assertSame("HEAD\n", $result->text);
    }

    public function testObjectSourceThrowsTypeError(): void
    {
        $source = new \stdClass();

        $this->assertThrows(
            \TypeError::class,
            static fn() => V4A::apply($source, "@@\n-x\n+y")
        );
    }

    public function testPrefixAnchorFallbackOnLongerLine(): void
    {
        $result = V4A::apply(
            'const foobar = 1',
            "@@ const foo\n-const foobar = 1\n+const foobar = 2"
        );

        $this->assertSame('const foobar = 2', $result->text);
    }

    public function testRepeatedBlockEditsOnlyFirst(): void
    {
        $source = "START\nval = 1\nEND\nSTART\nval = 1\nEND";
        $diff = "@@\n START\n-val = 1\n+val = 2\n END";

        $result = V4A::apply($source, $diff);

        $this->assertSame(
            "START\nval = 2\nEND\nSTART\nval = 1\nEND",
            $result->text
        );
    }

    public function testRepeatedKeyBlockAnchoredToSecondOccurrence(): void
    {
        $source = "top\nkey: 1\nmid\nkey: 1\nbot";
        $diff = "@@ mid\n mid\n-key: 1\n+key: 2\n bot";

        $result = V4A::apply($source, $diff);

        $this->assertSame("top\nkey: 1\nmid\nkey: 2\nbot", $result->text);
    }

    public function testTabVsSpaceIndentFuzzMatches(): void
    {
        $result = V4A::apply(
            "\tindented\nnext",
            "@@\n-\tindented\n+  indented\n next"
        );

        $this->assertSame("  indented\nnext", $result->text);
    }

    public function testTrailingNewlineInSourcePreserved(): void
    {
        $result = V4A::apply(
            "a\nb\n",
            "@@\n a\n-b\n+B\n \n"
        );

        $this->assertSame("a\nB\n", $result->text);
    }

    public function testTwoChangeGroupsSplitChunksWithCorrectLineNumbers(): void
    {
        $result = V4A::apply(
            "1\n2\n3\n4\n5",
            "@@\n 1\n-2\n+X\n 3\n-4\n+Y\n 5"
        );

        $this->assertSame("1\nX\n3\nY\n5", $result->text);
        $this->assertSame(
            [
                ['type' => DiffLineType::EQUAL, 'value' => '1', 'oldLine' => 1, 'newLine' => 1],
                ['type' => DiffLineType::DELETE, 'value' => '2', 'oldLine' => 2, 'newLine' => null],
                ['type' => DiffLineType::ADD, 'value' => 'X', 'oldLine' => null, 'newLine' => 2],
                ['type' => DiffLineType::EQUAL, 'value' => '3', 'oldLine' => 3, 'newLine' => 3],
                ['type' => DiffLineType::DELETE, 'value' => '4', 'oldLine' => 4, 'newLine' => null],
                ['type' => DiffLineType::ADD, 'value' => 'Y', 'oldLine' => null, 'newLine' => 4],
                ['type' => DiffLineType::EQUAL, 'value' => '5', 'oldLine' => 5, 'newLine' => 5],
            ],
            $this->mapDiff($result->diff)
        );
    }

    public function testNullSourceAndDiffYieldEmptySingleEqualLine(): void
    {
        $result = V4A::apply(null, null, ApplyMode::UPDATE);

        $this->assertSame('', $result->text);
        $this->assertSame('', $result->source);
        $this->assertSame(
            [
                ['type' => DiffLineType::EQUAL, 'value' => '', 'oldLine' => 1, 'newLine' => 1],
            ],
            $this->mapDiff($result->diff)
        );
    }

    public function testUnknownLinePrefixThrows(): void
    {
        $this->assertThrows(
            DiffSyntaxException::class,
            static fn() => V4A::apply('a', "@@\n a\n?weird"),
            'unexpected line prefix'
        );
    }

    public function testUnknownTripleStarMarkerInsideHunkThrows(): void
    {
        $this->assertThrows(
            DiffSyntaxException::class,
            static fn() => V4A::apply("a\nb", "@@\n a\n-b\n+B\n*** Unknown Marker"),
            'unexpected marker'
        );
    }

    public function testUnmappedUnicodeDoesNotNormalize(): void
    {
        $this->assertThrows(
            DiffSyntaxException::class,
            static fn() => V4A::apply("a\u{2016}b\nx", "@@\n-a|b\n+ok\n x"),
            'unmatched context'
        );
    }

    public function testUnmatchedContextThrows(): void
    {
        $this->assertThrows(
            DiffSyntaxException::class,
            static fn() => V4A::apply('a', "@@\n zzz\n-a")
        );
    }

    public function testUpdateSourceFieldIsCrlfNormalized(): void
    {
        $result = V4A::apply("a\r\nb", "@@\n a\n-b\n+B");

        $this->assertSame("a\nb", $result->source);
    }
}