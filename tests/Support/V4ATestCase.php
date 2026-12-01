<?php

declare(strict_types=1);

namespace Inilim\Test\Support;

use Inilim\V4A\Types\CharSegment;
use Inilim\V4A\Types\DiffLine;
use PHPUnit\Framework\TestCase;

abstract class V4ATestCase extends TestCase
{
    protected function assertThrows(
        string $exceptionClass,
        callable $callback,
        ?string $messageContains = null
    ): \Throwable {
        try {
            $callback();
        } catch (\Throwable $exception) {
            $this->assertInstanceOf($exceptionClass, $exception);

            if (null !== $messageContains) {
                $this->assertStringContainsString($messageContains, $exception->getMessage());
            }

            return $exception;
        }

        $this->fail(\sprintf('Failed asserting that exception of type "%s" is thrown.', $exceptionClass));
    }

    /**
     * @param list<DiffLine> $diff
     * @return list<array{type: string, value: string, oldLine: int|null, newLine: int|null}>
     */
    protected function mapDiff(array $diff): array
    {
        return \array_map(
            static fn(DiffLine $line): array => [
                'type' => $line->type,
                'value' => $line->value,
                'oldLine' => $line->oldLine,
                'newLine' => $line->newLine,
            ],
            $diff
        );
    }

    /**
     * @param list<CharSegment>|null $segments
     * @return list<array{type: string, value: string}>|null
     */
    protected function mapSegments(?array $segments): ?array
    {
        if (null === $segments) {
            return null;
        }

        return \array_map(
            static fn(CharSegment $segment): array => [
                'type' => $segment->type,
                'value' => $segment->value,
            ],
            $segments
        );
    }
}