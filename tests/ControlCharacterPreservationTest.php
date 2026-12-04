<?php

declare(strict_types=1);

namespace Inilim\Test;

use Inilim\V4A\V4A;
use Inilim\Test\Support\V4ATestCase;

final class ControlCharacterPreservationTest extends V4ATestCase
{
    private string $baseDir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->baseDir = \sys_get_temp_dir() . '/v4a-control-' . \bin2hex(\random_bytes(8));
        $this->assertTrue(\mkdir($this->baseDir, 0777, true));
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->baseDir);

        parent::tearDown();
    }

    public function testLiteralControlEscapeSequencesArePreservedInUntouchedSourceLines(): void
    {
        $escapes = [
            '\\0',
            '\\a',
            '\\b',
            '\\f',
            '\\n',
            '\\r',
            '\\t',
            '\\v',
            '\\e',
            '\\r\\n',
            '\\x00',
            '\\x1B',
            '\\x7F',
            '\\u{0000}',
            '\\u{000A}',
            '\\u{001B}',
            '\\u{007F}',
            '\\\\',
        ];

        foreach ($escapes as $escape) {
            $source = "<?php\n\$value = \"{$escape}\";\nTARGET\n";
            $diff = "@@ TARGET\n-TARGET\n+UPDATED";
            $result = V4A::apply($source, $diff);

            $this->assertSame(
                "<?php\n\$value = \"{$escape}\";\nUPDATED\n",
                $result->text,
                \sprintf('literal escape "%s" was modified', $escape)
            );
        }
    }

    public function testAllAsciiControlCharactersArePreservedInUntouchedSourceLines(): void
    {
        for ($code = 0; $code <= 0x1F; $code += 1) {
            $control = \chr($code);
            $source = "before\nprefix{$control}suffix\nTARGET\n";
            $diff = "@@ TARGET\n-TARGET\n+UPDATED";
            $result = V4A::apply($source, $diff);

            $this->assertSame(
                "before\nprefix{$control}suffix\nUPDATED\n",
                $result->text,
                \sprintf('control character 0x%02X was modified in an untouched source line', $code)
            );
        }

        $control = "\x7F";
        $source = "before\nprefix{$control}suffix\nTARGET\n";
        $diff = "@@ TARGET\n-TARGET\n+UPDATED";
        $result = V4A::apply($source, $diff);

        $this->assertSame(
            "before\nprefix{$control}suffix\nUPDATED\n",
            $result->text,
            'control character 0x7F was modified in an untouched source line'
        );
    }

    public function testAllSingleByteControlCharactersArePreservedInAddedContent(): void
    {
        for ($code = 0; $code <= 0x1F; $code += 1) {
            if (0x0A === $code) {
                continue;
            }

            $control = \chr($code);
            $result = V4A::apply(
                "TARGET\n",
                "@@ TARGET\n-TARGET\n+prefix{$control}suffix"
            );

            $this->assertSame(
                "prefix{$control}suffix\n",
                $result->text,
                \sprintf('control character 0x%02X was modified in added content', $code)
            );
        }

        $lineFeedResult = V4A::apply(
            "TARGET\n",
            "@@ TARGET\n-TARGET\n+prefix\n+suffix"
        );

        $this->assertSame(
            "prefix\nsuffix\n",
            $lineFeedResult->text,
            'line feed control character was modified in added content'
        );

        $control = "\x7F";
        $result = V4A::apply(
            "TARGET\n",
            "@@ TARGET\n-TARGET\n+prefix{$control}suffix"
        );

        $this->assertSame(
            "prefix{$control}suffix\n",
            $result->text,
            'control character 0x7F was modified in added content'
        );
    }

    public function testLiteralControlEscapeSequencesArePreservedInAddedContent(): void
    {
        $escapes = [
            '\\0',
            '\\a',
            '\\b',
            '\\f',
            '\\n',
            '\\r',
            '\\t',
            '\\v',
            '\\e',
            '\\r\\n',
            '\\x00',
            '\\x1B',
            '\\x7F',
        ];

        foreach ($escapes as $escape) {
            $result = V4A::apply(
                "TARGET\n",
                "@@ TARGET\n-TARGET\n+{$escape}"
            );

            $this->assertSame(
                $escape . "\n",
                $result->text,
                \sprintf('literal escape "%s" was modified in added content', $escape)
            );
        }
    }

    public function testGeneratePreservesLiteralControlEscapeSequences(): void
    {
        $literalLine = '$value = "\\r\\n";';
        $source = "<?php\n{$literalLine}\nTARGET\n";
        $target = "<?php\n{$literalLine}\nUPDATED\n";

        $patch = V4A::generate($source, $target);

        $this->assertStringContainsString($literalLine, $patch);
        $this->assertSame($target, V4A::apply($source, $patch)->text);
    }

    public function testApplyFilePreservesLiteralControlEscapeSequences(): void
    {
        $path = $this->path('literal.txt');
        $literalLine = '$value = "\\n";';
        $this->assertNotFalse(
            \file_put_contents($path, "<?php\n{$literalLine}\nTARGET\n")
        );

        $result = V4A::applyFile($path, "@@ TARGET\n-TARGET\n+UPDATED");

        $this->assertTrue($result->written);
        $this->assertSame(
            "<?php\n{$literalLine}\nUPDATED\n",
            \file_get_contents($path)
        );
    }

    private function path(string $relativePath): string
    {
        return $this->baseDir . \DIRECTORY_SEPARATOR . $relativePath;
    }

    private function removeDirectory(string $directory): void
    {
        if (!\is_dir($directory)) {
            return;
        }

        $items = \scandir($directory);

        if (false === $items) {
            return;
        }

        foreach ($items as $item) {
            if ('.' === $item || '..' === $item) {
                continue;
            }

            $path = $directory . \DIRECTORY_SEPARATOR . $item;

            if (\is_dir($path)) {
                $this->removeDirectory($path);
                continue;
            }

            @\unlink($path);
        }

        @\rmdir($directory);
    }
}