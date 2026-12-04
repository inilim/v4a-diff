<?php

declare(strict_types=1);

namespace Inilim\V4A;

use Inilim\Tool\File;
use Inilim\Tool\FS;
use Inilim\V4A\Exception\DiffRangeException;
use Inilim\V4A\Exception\FileOperationException;
use Inilim\V4A\Internal\DiffGenerator;
use Inilim\V4A\Internal\FilePatcher;
use Inilim\V4A\Internal\MultiFilePatcher;
use Inilim\V4A\Internal\Text;
use Inilim\V4A\Types\ApplyDiffResult;
use Inilim\V4A\Types\DiffChunk;
use Inilim\V4A\Types\DiffLine;
use Inilim\V4A\Types\FileApplyResult;
use Inilim\V4A\Types\MultiFileApplyResult;

/**
 * V4A context-anchored diff applicator.
 * @api
 */
final class V4A
{
    private const ENVELOPE_EXACT = [
        '*** Begin Patch',
        '*** End Patch',
        '\\ No newline at end of file',
    ];

    private const ENVELOPE_PREFIXES = [
        '*** Add File:',
        '*** Delete File:',
        '*** Move to:',
        '*** Update File:',
        '--- a/',
        '--- a\\',
        '+++ b/',
        '+++ b\\',
    ];

    private function __construct()
    {
    }

    public static function apply(
        ?string $sourceText,
        ?string $diffText,
        ApplyMode|string $mode = ApplyMode::UPDATE
    ): ApplyDiffResult {
        $sourceText = Text::normalizeNewlines($sourceText ?? '');
        $diffText = $diffText ?? '';
        $mode = ApplyMode::fromInput($mode);

        if (ApplyMode::DELETE === $mode) {
            return self::buildResult(
                $sourceText,
                '',
                \explode("\n", $sourceText),
                DiffLineType::DELETE
            );
        }

        $diffLines = self::stripLeadingEmpty(
            self::stripEnvelope(Parser::normalizeDiffLines($diffText))
        );

        if (ApplyMode::CREATE === $mode) {
            $resultLines = Parser::parseCreateDiff($diffLines);
            $resultText = \implode("\n", $resultLines);

            return self::buildResult(
                $sourceText,
                $resultText,
                $resultLines,
                DiffLineType::ADD
            );
        }

        $parsedUpdate = Parser::parseUpdateDiff($diffLines, $sourceText);

        return self::applyChunks($sourceText, $parsedUpdate->diffChunks);
    }

    public static function applyString(
        ?string $sourceText,
        ?string $diffText,
        ApplyMode|string $mode = ApplyMode::UPDATE
    ): ApplyDiffResult {
        return self::apply($sourceText, $diffText, $mode);
    }

    /**
     * @return list<DiffLine>
     */
    public static function refine(mixed $diffLines): array
    {
        return Refiner::refine($diffLines);
    }

    public static function generate(
        ?string $sourceText,
        ?string $targetText,
        int $contextLines = 3
    ): string {
        return DiffGenerator::generate($sourceText, $targetText, $contextLines);
    }

    public static function generateString(
        ?string $sourceText,
        ?string $targetText,
        int $contextLines = 3
    ): string {
        return self::generate($sourceText, $targetText, $contextLines);
    }

    public static function generateFile(
        string $sourcePath,
        string $targetPath,
        ?string $filePath = null,
        int $contextLines = 3
    ): string {
        $sourceText = self::readFile($sourcePath);
        $targetText = self::readFile($targetPath);
        $patchText = self::generate($sourceText, $targetText, $contextLines);

        if ('' === $patchText) {
            return '';
        }

        $resolvedFilePath = $filePath;

        if (null === $resolvedFilePath || '' === $resolvedFilePath) {
            $resolvedFilePath = $sourcePath;
        }

        return \sprintf("*** Update File: %s\n%s", $resolvedFilePath, $patchText);
    }

    public static function applyFile(
        string $path,
        string $diffText,
        ApplyMode|string $mode = ApplyMode::UPDATE,
        ?string $targetPath = null,
        bool $dryRun = false
    ): FileApplyResult {
        return FilePatcher::apply(
            $path,
            $diffText,
            ApplyMode::fromInput($mode),
            $targetPath,
            $dryRun
        );
    }

    public static function applyToFile(
        string $path,
        string $diffText,
        ApplyMode|string $mode = ApplyMode::UPDATE,
        ?string $targetPath = null,
        bool $dryRun = false
    ): FileApplyResult {
        return self::applyFile($path, $diffText, $mode, $targetPath, $dryRun);
    }

    public static function previewFile(
        string $path,
        string $diffText,
        ApplyMode|string $mode = ApplyMode::UPDATE,
        ?string $targetPath = null
    ): FileApplyResult {
        return self::applyFile($path, $diffText, $mode, $targetPath, true);
    }

    public static function applyFiles(
        string $diffText,
        string $basePath = '.',
        bool $dryRun = false
    ): MultiFileApplyResult {
        return MultiFilePatcher::apply($diffText, $basePath, $dryRun);
    }

    public static function applyPatch(
        string $diffText,
        string $basePath = '.',
        bool $dryRun = false
    ): MultiFileApplyResult {
        return self::applyFiles($diffText, $basePath, $dryRun);
    }

    public static function applyMultiFile(
        string $diffText,
        string $basePath = '.',
        bool $dryRun = false
    ): MultiFileApplyResult {
        return self::applyFiles($diffText, $basePath, $dryRun);
    }

    public static function previewFiles(
        string $diffText,
        string $basePath = '.'
    ): MultiFileApplyResult {
        return self::applyFiles($diffText, $basePath, true);
    }

    public static function previewPatch(
        string $diffText,
        string $basePath = '.'
    ): MultiFileApplyResult {
        return self::previewFiles($diffText, $basePath);
    }

    public static function previewMultiFile(
        string $diffText,
        string $basePath = '.'
    ): MultiFileApplyResult {
        return self::previewFiles($diffText, $basePath);
    }

    /**
     * Extract affected file paths from a multi-file patch without filesystem access.
     *
     * @return list<string>
     */
    public static function extractFiles(
        string $diffText,
        string $basePath = '.'
    ): array {
        return MultiFilePatcher::extractFiles($diffText, $basePath);
    }

    /**
     * @param list<DiffChunk> $diffChunks
     */
    private static function applyChunks(string $sourceText, array $diffChunks): ApplyDiffResult
    {
        $sourceLines = \explode("\n", $sourceText);
        $sourceLineCount = \count($sourceLines);
        $outputLines = [];
        $diffOutput = [];
        $sourceOffset = 0;
        $newLineCounter = 1;

        foreach ($diffChunks as $diffChunk) {
            if ($diffChunk->sourceIndex > $sourceLineCount) {
                throw new DiffRangeException(
                    \sprintf(
                        'chunk targets source line %d but source has only %d line(s) (sourceIndex=%d, deletedLines=%d, insertedLines=%d)',
                        $diffChunk->sourceIndex + 1,
                        $sourceLineCount,
                        $diffChunk->sourceIndex,
                        \count($diffChunk->deletedLines),
                        \count($diffChunk->insertedLines)
                    )
                );
            }

            if ($sourceOffset > $diffChunk->sourceIndex) {
                throw new DiffRangeException(
                    \sprintf(
                        'overlapping diff chunks: next chunk targets source line %d but cursor is already at source line %d (sourceIndex=%d, sourceOffset=%d, sourceLines=%d)',
                        $diffChunk->sourceIndex + 1,
                        $sourceOffset + 1,
                        $diffChunk->sourceIndex,
                        $sourceOffset,
                        $sourceLineCount
                    )
                );
            }

            for (
                $lineIndex = $sourceOffset;
                $lineIndex < $diffChunk->sourceIndex;
                $lineIndex += 1
            ) {
                $value = $sourceLines[$lineIndex];
                $outputLines[] = $value;
                $diffOutput[] = new DiffLine(
                    DiffLineType::EQUAL,
                    $value,
                    $lineIndex + 1,
                    $newLineCounter
                );
                $newLineCounter += 1;
            }

            $sourceOffset = $diffChunk->sourceIndex;

            foreach ($diffChunk->deletedLines as $deletedLine) {
                $diffOutput[] = new DiffLine(
                    DiffLineType::DELETE,
                    $deletedLine,
                    $sourceOffset + 1,
                    null
                );
                $sourceOffset += 1;
            }

            foreach ($diffChunk->insertedLines as $insertedLine) {
                $outputLines[] = $insertedLine;
                $diffOutput[] = new DiffLine(
                    DiffLineType::ADD,
                    $insertedLine,
                    null,
                    $newLineCounter
                );
                $newLineCounter += 1;
            }
        }

        for ($lineIndex = $sourceOffset; $lineIndex < $sourceLineCount; $lineIndex += 1) {
            $value = $sourceLines[$lineIndex];
            $outputLines[] = $value;
            $diffOutput[] = new DiffLine(
                DiffLineType::EQUAL,
                $value,
                $lineIndex + 1,
                $newLineCounter
            );
            $newLineCounter += 1;
        }

        return new ApplyDiffResult(
            \implode("\n", $outputLines),
            $diffOutput,
            $sourceText
        );
    }

    /**
     * @param list<string> $lines
     */
    private static function buildResult(
        string $sourceText,
        string $resultText,
        array $lines,
        string $type
    ): ApplyDiffResult {
        $diffOutput = [];

        foreach ($lines as $index => $value) {
            $oldLine = DiffLineType::DELETE === $type ? $index + 1 : null;
            $newLine = DiffLineType::ADD === $type ? $index + 1 : null;
            $diffOutput[] = new DiffLine($type, $value, $oldLine, $newLine);
        }

        return new ApplyDiffResult($resultText, $diffOutput, $sourceText);
    }

    /**
     * @param list<string> $diffLines
     * @return list<string>
     */
    private static function stripEnvelope(array $diffLines): array
    {
        $filteredLines = [];

        foreach ($diffLines as $currentLine) {
            $trimmedLine = Text::trim($currentLine);

            if (\in_array($trimmedLine, self::ENVELOPE_EXACT, true)) {
                continue;
            }

            $hasPrefix = false;

            foreach (self::ENVELOPE_PREFIXES as $prefix) {
                if (\str_starts_with($trimmedLine, $prefix)) {
                    $hasPrefix = true;
                    break;
                }
            }

            if ($hasPrefix) {
                continue;
            }

            $filteredLines[] = $currentLine;
        }

        return $filteredLines;
    }

    /**
     * @param list<string> $diffLines
     * @return list<string>
     */
    private static function stripLeadingEmpty(array $diffLines): array
    {
        $startIndex = 0;
        $lineCount = \count($diffLines);

        while ($startIndex < $lineCount && '' === $diffLines[$startIndex]) {
            $startIndex += 1;
        }

        if (0 === $startIndex) {
            return $diffLines;
        }

        return \array_slice($diffLines, $startIndex);
    }

    private static function readFile(string $path): string
    {
        if (!FS::isFile($path)) {
            throw new FileOperationException(
                \sprintf('file does not exist for diff generation: %s', $path)
            );
        }

        $sourceText = File::get($path)['result'];

        if (null === $sourceText) {
            throw new FileOperationException(
                \sprintf('unable to read file for diff generation: %s', $path)
            );
        }

        return $sourceText;
    }
}