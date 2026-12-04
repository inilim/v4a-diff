<?php

declare(strict_types=1);

namespace Inilim\Test;

use Inilim\V4A\DiffLineType;
use Inilim\V4A\V4A;
use Inilim\Test\Support\TempDirectoryTestCase;

final class ResultSerializationTest extends TempDirectoryTestCase
{
    public function testApplyDiffResultToArrayOmitsSegmentsUntilRefined(): void
    {
        $result = V4A::apply("old\n", "@@\n-old\n+older");
        $array = $result->toArray();

        $this->assertSame(['text', 'diff', 'source'], \array_keys($array));
        $this->assertSame("older\n", $array['text']);
        $this->assertSame("old\n", $array['source']);
        $this->assertArrayNotHasKey('segments', $array['diff'][0]);
        $this->assertSame(
            [
                'type' => DiffLineType::DELETE,
                'value' => 'old',
                'oldLine' => 1,
                'newLine' => null,
            ],
            $array['diff'][0]
        );

        $refined = V4A::refine($result->diff);

        $this->assertSame(
            [['type' => DiffLineType::EQUAL, 'value' => 'old']],
            $this->mapSegments($refined[0]->segments)
        );
        $this->assertSame(
            [
                ['type' => DiffLineType::EQUAL, 'value' => 'old'],
                ['type' => DiffLineType::ADD, 'value' => 'er'],
            ],
            $this->mapSegments($refined[1]->segments)
        );

        $refinedArray = $refined[1]->toArray();
        $this->assertArrayHasKey('segments', $refinedArray);
        $this->assertSame(
            [
                ['type' => DiffLineType::EQUAL, 'value' => 'old'],
                ['type' => DiffLineType::ADD, 'value' => 'er'],
            ],
            $refinedArray['segments']
        );
    }

    public function testMultiFileApplyResultToArrayContainsFileMetadata(): void
    {
        $patch = <<<'DIFF'
*** Add File: nested/result.txt
+value
DIFF;

        $result = V4A::applyFiles($patch, $this->baseDir);
        $array = $result->toArray();

        $this->assertSame(['files', 'diff', 'basePath', 'dryRun'], \array_keys($array));
        $this->assertSame($patch, $array['diff']);
        $this->assertSame($this->baseDir, $array['basePath']);
        $this->assertFalse($array['dryRun']);
        $this->assertCount(1, $array['files']);

        $file = $array['files'][0];

        $this->assertSame(
            ['result', 'sourcePath', 'targetPath', 'written', 'deleted', 'dryRun'],
            \array_keys($file)
        );
        $this->assertSame($this->path('nested/result.txt'), $file['sourcePath']);
        $this->assertSame($this->path('nested/result.txt'), $file['targetPath']);
        $this->assertTrue($file['written']);
        $this->assertFalse($file['deleted']);
        $this->assertFalse($file['dryRun']);
        $this->assertSame('value', $file['result']['text']);
        $this->assertSame('', $file['result']['source']);
        $this->assertSame(DiffLineType::ADD, $file['result']['diff'][0]['type']);
        $this->assertSame('value', $file['result']['diff'][0]['value']);
    }
}