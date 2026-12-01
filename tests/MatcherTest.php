<?php

declare(strict_types=1);

namespace Inilim\Test;

use Inilim\V4A\Exception\DiffSyntaxException;
use Inilim\V4A\Matcher;
use Inilim\V4A\Types\ParserState;
use Inilim\Test\Support\V4ATestCase;

final class MatcherTest extends V4ATestCase
{
    public function testAnchorStrategiesFirstIsIdentity(): void
    {
        $strategies = Matcher::anchorStrategies();
        $mapFn = $strategies[0]->mapFn;

        $this->assertSame('  hello  ', $mapFn('  hello  '));
        $this->assertSame(0, $strategies[0]->fuzzScore);
    }

    public function testAnchorStrategiesHasThreeStrategies(): void
    {
        $this->assertCount(3, Matcher::anchorStrategies());
    }

    public function testAnchorStrategiesSecondIsTrim(): void
    {
        $strategies = Matcher::anchorStrategies();
        $mapFn = $strategies[1]->mapFn;

        $this->assertSame('hello', $mapFn('  hello  '));
        $this->assertSame(1, $strategies[1]->fuzzScore);
    }

    public function testContextStrategiesFifthNormalizesUnicode(): void
    {
        $strategies = Matcher::contextStrategies();
        $mapFn = $strategies[4]->mapFn;

        $this->assertSame('"hello"', $mapFn("\u{201C}hello\u{201D}"));
        $this->assertSame('a-b', $mapFn("a\u{2014}b"));
        $this->assertSame('a b', $mapFn("a\u{00A0}b"));
        $this->assertSame(1000, $strategies[4]->fuzzScore);
    }

    public function testContextStrategiesFirstIsIdentityWithZeroFuzz(): void
    {
        $strategies = Matcher::contextStrategies();

        $this->assertSame(0, $strategies[0]->fuzzScore);
    }

    public function testContextStrategiesFourthIsTrimWithFuzzHundred(): void
    {
        $strategies = Matcher::contextStrategies();
        $mapFn = $strategies[3]->mapFn;

        $this->assertSame('hello', $mapFn('  hello  '));
        $this->assertSame(100, $strategies[3]->fuzzScore);
    }

    public function testContextStrategiesHasFiveStrategies(): void
    {
        $this->assertCount(5, Matcher::contextStrategies());
    }

    public function testContextStrategiesSecondIsTrimEndWithFuzzOne(): void
    {
        $strategies = Matcher::contextStrategies();
        $mapFn = $strategies[1]->mapFn;

        $this->assertSame('  hello', $mapFn('  hello  '));
        $this->assertSame(1, $strategies[1]->fuzzScore);
    }

    public function testContextStrategiesThirdIsCollapseSpaceWithFuzzFifty(): void
    {
        $strategies = Matcher::contextStrategies();
        $mapFn = $strategies[2]->mapFn;

        $this->assertSame('hello world', $mapFn('  hello  world  '));
        $this->assertSame(50, $strategies[2]->fuzzScore);
    }

    public function testFindContextEofFallbackReturnsMinusOneWhenNothingMatches(): void
    {
        $match = Matcher::findContext(['aaa', 'bbb'], ['zzz'], 0, true);

        $this->assertSame(-1, $match->matchedIndex);
    }

    public function testFindContextEofModeFallsBackWithPenalty(): void
    {
        $match = Matcher::findContext(['aaa', 'bbb', 'ccc'], ['aaa'], 0, true);

        $this->assertSame(0, $match->matchedIndex);
        $this->assertSame(10000, $match->fuzzScore);
    }

    public function testFindContextEofModeMatchesAtEndOfFile(): void
    {
        $match = Matcher::findContext(['aaa', 'bbb', 'ccc'], ['ccc'], 0, true);

        $this->assertSame(2, $match->matchedIndex);
        $this->assertSame(0, $match->fuzzScore);
    }

    public function testFindContextEofPrefersTailOverEarlierDuplicate(): void
    {
        $match = Matcher::findContext(['dup', 'x', 'dup'], ['dup'], 0, true);

        $this->assertSame(2, $match->matchedIndex);
        $this->assertSame(0, $match->fuzzScore);
    }

    public function testFindContextDoesNotMatchBeforeStartIndex(): void
    {
        $match = Matcher::findContext(['aaa', 'bbb', 'aaa'], ['aaa'], 1, false);

        $this->assertSame(2, $match->matchedIndex);
    }

    public function testFindContextEmptyContextReturnsStartIndex(): void
    {
        $match = Matcher::findContext(['aaa', 'bbb'], [], 0, false);

        $this->assertSame(0, $match->matchedIndex);
        $this->assertSame(0, $match->fuzzScore);
    }

    public function testFindContextExactMatchAtOffset(): void
    {
        $match = Matcher::findContext(['aaa', 'bbb', 'ccc'], ['bbb', 'ccc'], 1, false);

        $this->assertSame(1, $match->matchedIndex);
        $this->assertSame(0, $match->fuzzScore);
    }

    public function testFindContextExactMatchReturnsIndexZero(): void
    {
        $match = Matcher::findContext(['aaa', 'bbb', 'ccc'], ['aaa', 'bbb'], 0, false);

        $this->assertSame(0, $match->matchedIndex);
        $this->assertSame(0, $match->fuzzScore);
    }

    public function testFindContextMultiLineContextMatch(): void
    {
        $match = Matcher::findContext(
            ['aaa', 'bbb', 'ccc', 'ddd'],
            ['bbb', 'ccc'],
            0,
            false
        );

        $this->assertSame(1, $match->matchedIndex);
        $this->assertSame(0, $match->fuzzScore);
    }

    public function testFindContextReturnsMinusOneForNoMatch(): void
    {
        $match = Matcher::findContext(['aaa', 'bbb'], ['zzz'], 0, false);

        $this->assertSame(-1, $match->matchedIndex);
    }

    public function testFindContextTrimFuzzMatchesLeadingAndTrailingWhitespace(): void
    {
        $match = Matcher::findContext(['  aaa  '], ['aaa'], 0, false);

        $this->assertSame(0, $match->matchedIndex);
        $this->assertSame(50, $match->fuzzScore);
    }

    public function testFindContextTrimEndFuzzMatchesTrailingWhitespace(): void
    {
        $match = Matcher::findContext(['aaa  ', 'bbb'], ['aaa'], 0, false);

        $this->assertSame(0, $match->matchedIndex);
        $this->assertSame(1, $match->fuzzScore);
    }

    public function testFindContextUnicodeFuzzMatchesEmDash(): void
    {
        $match = Matcher::findContext(["a \u{2014} b"], ['a - b'], 0, false);

        $this->assertSame(0, $match->matchedIndex);
        $this->assertSame(1000, $match->fuzzScore);
    }

    public function testFindContextUnicodeFuzzMatchesNonBreakingSpace(): void
    {
        $match = Matcher::findContext(["a\u{00A0}b"], ['a b'], 0, false);

        $this->assertSame(0, $match->matchedIndex);
        $this->assertSame(50, $match->fuzzScore);
    }

    public function testFindContextUnicodeFuzzMatchesSmartQuotes(): void
    {
        $match = Matcher::findContext(["\u{201C}hello\u{201D}"], ['"hello"'], 0, false);

        $this->assertSame(0, $match->matchedIndex);
        $this->assertSame(1000, $match->fuzzScore);
    }

    public function testResolveAnchorAccumulatesFuzzScoreInState(): void
    {
        $state = $this->makeState();
        $state->fuzzScore = 5;

        $anchorIndex = Matcher::resolveAnchor('bbb', ['aaa', '  bbb  ', 'ccc'], 0, $state);

        $this->assertSame(1, $anchorIndex);
        $this->assertSame(6, $state->fuzzScore);
    }

    public function testResolveAnchorAllWhitespaceAnchorIsNotResolvedByPrefixFallback(): void
    {
        $state = $this->makeState();

        $anchorIndex = Matcher::resolveAnchor('   ', ['aaa', 'bbb'], 0, $state);

        $this->assertSame(0, $anchorIndex);
        $this->assertSame(0, $state->fuzzScore);
    }

    public function testResolveAnchorExactAnchorMatchReturnsIndex(): void
    {
        $state = $this->makeState();

        $anchorIndex = Matcher::resolveAnchor('bbb', ['aaa', 'bbb', 'ccc'], 0, $state);

        $this->assertSame(1, $anchorIndex);
        $this->assertSame(0, $state->fuzzScore);
    }

    public function testResolveAnchorPrefixFallbackAddsIdentityFuzzPlusFive(): void
    {
        $state = $this->makeState();

        $anchorIndex = Matcher::resolveAnchor('func', ['x', 'func longName'], 0, $state);

        $this->assertSame(1, $anchorIndex);
        $this->assertSame(5, $state->fuzzScore);
    }

    public function testResolveAnchorPrefixFallbackResolvesOnLongerSourceLine(): void
    {
        $state = $this->makeState();

        $anchorIndex = Matcher::resolveAnchor(
            'const foo',
            ['x', 'const foobar = 1'],
            0,
            $state
        );

        $this->assertSame(1, $anchorIndex);
    }

    public function testResolveAnchorReturnsSourceOffsetWhenNotFound(): void
    {
        $state = $this->makeState();

        $anchorIndex = Matcher::resolveAnchor('zzz', ['aaa', 'bbb'], 0, $state);

        $this->assertSame(0, $anchorIndex);
    }

    public function testResolveAnchorSearchesForwardFromSourceOffset(): void
    {
        $state = $this->makeState();

        $anchorIndex = Matcher::resolveAnchor('ccc', ['aaa', 'bbb', 'ccc', 'ddd'], 1, $state);

        $this->assertSame(2, $anchorIndex);
    }

    public function testResolveAnchorSkipsPreMatchAndKeepsSourceOffset(): void
    {
        $state = $this->makeState();

        $anchorIndex = Matcher::resolveAnchor('aaa', ['aaa', 'bbb', 'ccc'], 2, $state);

        $this->assertSame(2, $anchorIndex);
    }

    public function testResolveAnchorThrowsOnAmbiguousExactAnchor(): void
    {
        $state = $this->makeState();

        $this->assertThrows(
            DiffSyntaxException::class,
            static fn() => Matcher::resolveAnchor('dup', ['dup', 'x', 'dup'], 0, $state),
            'ambiguous anchor'
        );
    }

    public function testResolveAnchorTrimFuzzMatchesAnchorWithWhitespace(): void
    {
        $state = $this->makeState();

        $anchorIndex = Matcher::resolveAnchor('bbb', ['aaa', '  bbb  ', 'ccc'], 0, $state);

        $this->assertSame(1, $anchorIndex);
        $this->assertSame(1, $state->fuzzScore);
    }

    public function testResolveAnchorUnicodeFuzzMatchesAnchorWithSmartChars(): void
    {
        $state = $this->makeState();

        $anchorIndex = Matcher::resolveAnchor(
            '"hello"',
            ['aaa', "\u{201C}hello\u{201D}", 'ccc'],
            0,
            $state
        );

        $this->assertSame(1, $anchorIndex);
        $this->assertSame(10, $state->fuzzScore);
    }

    public function testResolveAnchorUnmatchedAnchorReturnsSourceOffsetWithoutFuzz(): void
    {
        $state = $this->makeState();

        $anchorIndex = Matcher::resolveAnchor('zzz', ['aaa', 'bbb'], 1, $state);

        $this->assertSame(1, $anchorIndex);
        $this->assertSame(0, $state->fuzzScore);
    }

    private function makeState(): ParserState
    {
        return new ParserState([], 0, 0);
    }
}