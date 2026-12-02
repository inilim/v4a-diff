<?php

declare(strict_types=1);

namespace Inilim\Test;

use Inilim\V4A\Matcher;
use Inilim\Test\Support\V4ATestCase;

final class DonorMatcherTest extends V4ATestCase
{
    public function testFindContextEmptyContextUsesProvidedStartIndex(): void
    {
        $match = Matcher::findContext(['line 1', 'line 2'], [], 5, false);

        $this->assertSame(5, $match->matchedIndex);
        $this->assertSame(0, $match->fuzzScore);
    }

    public function testFindContextPrefersExactMatchOverEarlierFuzzyMatch(): void
    {
        $match = Matcher::findContext(
            ['line 2 ', 'line 2'],
            ['line 2'],
            0,
            false
        );

        $this->assertSame(1, $match->matchedIndex);
        $this->assertSame(0, $match->fuzzScore);
    }

    public function testFindContextPrefersRstripMatchOverLaterFullTrimMatch(): void
    {
        $match = Matcher::findContext(
            ['  line 2  ', 'line 2  '],
            ['line 2'],
            0,
            false
        );

        $this->assertSame(1, $match->matchedIndex);
        $this->assertSame(1, $match->fuzzScore);
    }
}