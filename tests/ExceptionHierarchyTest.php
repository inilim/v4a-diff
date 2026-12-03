<?php

declare(strict_types=1);

namespace Inilim\Test;

use Inilim\V4A\ApplyMode;
use Inilim\V4A\Exception\DiffRangeException;
use Inilim\V4A\Exception\DiffSyntaxException;
use Inilim\V4A\Exception\FileOperationException;
use Inilim\V4A\Exception\InvalidApplyModeException;
use Inilim\V4A\Exception\V4AException;
use Inilim\V4A\V4A;
use Inilim\Test\Support\V4ATestCase;

final class ExceptionHierarchyTest extends V4ATestCase
{
    public function testCustomExceptionsShareBaseException(): void
    {
        $this->assertTrue(\is_subclass_of(DiffSyntaxException::class, V4AException::class));
        $this->assertTrue(\is_subclass_of(DiffRangeException::class, V4AException::class));
        $this->assertTrue(\is_subclass_of(FileOperationException::class, V4AException::class));
        $this->assertTrue(\is_subclass_of(InvalidApplyModeException::class, V4AException::class));
        $this->assertTrue(\is_subclass_of(V4AException::class, \RuntimeException::class));
    }

    public function testDiffSyntaxExceptionIncludesContextDetails(): void
    {
        $exception = $this->assertThrows(
            DiffSyntaxException::class,
            static fn() => V4A::apply('a', "@@\n zzz\n-a")
        );

        $this->assertInstanceOf(V4AException::class, $exception);
        $this->assertStringContainsString('unmatched context', $exception->getMessage());
        $this->assertStringContainsString('source line', $exception->getMessage());
        $this->assertStringContainsString('zzz', $exception->getMessage());
    }

    public function testInvalidApplyModeExceptionListsValidModes(): void
    {
        $exception = $this->assertThrows(
            InvalidApplyModeException::class,
            static fn() => V4A::apply('', '', 'invalid-mode'),
            'invalid apply mode'
        );

        $this->assertInstanceOf(V4AException::class, $exception);
        $this->assertStringContainsString('"invalid-mode"', $exception->getMessage());
        $this->assertStringContainsString('create, delete, move, update', $exception->getMessage());
    }

    public function testFileOperationExceptionIncludesOperationAndPath(): void
    {
        $path = \sys_get_temp_dir() . '/v4a-missing-' . \bin2hex(\random_bytes(8)) . '.txt';

        $exception = $this->assertThrows(
            FileOperationException::class,
            static fn() => V4A::applyFile($path, '', ApplyMode::UPDATE),
            'file does not exist'
        );

        $this->assertInstanceOf(V4AException::class, $exception);
        $this->assertStringContainsString($path, $exception->getMessage());
        $this->assertStringContainsString('update', $exception->getMessage());
    }
}