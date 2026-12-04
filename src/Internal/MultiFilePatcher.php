<?php

declare(strict_types=1);

namespace Inilim\V4A\Internal;

use Inilim\Tool\File;
use Inilim\Tool\FS;
use Inilim\V4A\ApplyMode;
use Inilim\V4A\Exception\DiffSyntaxException;
use Inilim\V4A\Exception\FileOperationException;
use Inilim\V4A\Parser;
use Inilim\V4A\Types\ApplyDiffResult;
use Inilim\V4A\Types\FileApplyResult;
use Inilim\V4A\Types\MultiFileApplyResult;
use Inilim\V4A\V4A;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Filesystem\Path;

/**
 * Applies multi-file V4A patches with routing and rollback.
 * @internal
 */
final class MultiFilePatcher
{
    private const ADD_FILE_PREFIX = '*** Add File:';
    private const BEGIN_PATCH = '*** Begin Patch';
    private const DELETE_FILE_PREFIX = '*** Delete File:';
    private const END_PATCH = '*** End Patch';
    private const MOVE_TO_PREFIX = '*** Move to:';
    private const UPDATE_FILE_PREFIX = '*** Update File:';

    private function __construct()
    {
    }

    /**
     * @return list<string>
     */
    public static function extractFiles(string $diffText, string $basePath = '.'): array
    {
        $resolvedBasePath = self::resolveBasePath($basePath);
        $operations = self::parseOperations($diffText, $resolvedBasePath);
        $files = [];

        foreach ($operations as $operation) {
            $path = $operation['path'];
            $files[$path] = $path;
            $targetPath = $operation['targetPath'];

            if (null !== $targetPath) {
                $files[$targetPath] = $targetPath;
            }
        }

        return \array_values($files);
    }

    public static function apply(
        string $diffText,
        string $basePath,
        bool $dryRun = false
    ): MultiFileApplyResult {
        $resolvedBasePath = self::resolveBasePath($basePath);
        $operations = self::parseOperations($diffText, $resolvedBasePath);
        $virtualFileSystem = new VirtualFileSystem();
        $fileResults = [];

        foreach ($operations as $operation) {
            $path = $operation['path'];
            $mode = $operation['mode'];
            $sectionLine = $operation['headerLine'];

            if (ApplyMode::CREATE === $mode) {
                $state = $virtualFileSystem->read($path);

                if ($state['exists']) {
                    throw new FileOperationException(
                        \sprintf('file already exists for create operation: %s', $path)
                    );
                }

                $result = self::applyWithContext(
                    $path,
                    null,
                    $sectionLine,
                    '',
                    $operation['diffText'],
                    ApplyMode::CREATE
                );
                $virtualFileSystem->write($path, $result->text, null);
                $fileResults[] = new FileApplyResult($result, $path, $path, true, false, $dryRun);

                continue;
            }

            if (ApplyMode::DELETE === $mode) {
                $state = $virtualFileSystem->read($path);

                if (!$state['exists']) {
                    throw new FileOperationException(
                        \sprintf('file does not exist for delete operation: %s', $path)
                    );
                }

                $result = self::applyWithContext(
                    $path,
                    null,
                    $sectionLine,
                    $state['content'],
                    $operation['diffText'],
                    ApplyMode::DELETE
                );
                $virtualFileSystem->remove($path);
                $fileResults[] = new FileApplyResult($result, $path, null, false, true, $dryRun);

                continue;
            }

            $state = $virtualFileSystem->read($path);

            if (!$state['exists']) {
                throw new FileOperationException(
                    \sprintf('file does not exist for update operation: %s', $path)
                );
            }

            $result = self::applyWithContext(
                $path,
                $operation['targetPath'],
                $sectionLine,
                $state['content'],
                $operation['diffText'],
                ApplyMode::UPDATE
            );
            $targetPath = $operation['targetPath'] ?? $path;

            if ($targetPath === $path) {
                $written = $result->text !== $state['content'];
                $virtualFileSystem->write($path, $result->text, $state['mode']);
                $fileResults[] = new FileApplyResult($result, $path, $path, $written, false, $dryRun);

                continue;
            }

            $targetState = $virtualFileSystem->read($targetPath);

            if ($targetState['exists']) {
                throw new FileOperationException(
                    \sprintf(
                        'target file already exists for move operation: %s (source: %s)',
                        $targetPath,
                        $path
                    )
                );
            }

            $virtualFileSystem->remove($path);
            $virtualFileSystem->write($targetPath, $result->text, $state['mode']);
            $fileResults[] = new FileApplyResult($result, $path, $targetPath, true, false, $dryRun);
        }

        if (!$dryRun) {
            self::commit($virtualFileSystem);
        }

        return new MultiFileApplyResult($fileResults, $diffText, $resolvedBasePath, $dryRun);
    }

    /**
     * @return list<array{mode: ApplyMode, path: string, targetPath: ?string, diffText: string, headerLine: int}>
     */
    private static function parseOperations(string $diffText, string $basePath): array
    {
        $lines = Parser::normalizeDiffLines($diffText);
        $operations = [];
        $lineCount = \count($lines);
        $lineIndex = 0;
        $pendingMoveTarget = null;
        $pendingMoveLine = null;

        while ($lineIndex < $lineCount) {
            $rawLine = $lines[$lineIndex];
            $trimmedLine = Text::trim($rawLine);

            if (
                '' === $trimmedLine
                || self::BEGIN_PATCH === $trimmedLine
                || self::END_PATCH === $trimmedLine
            ) {
                $lineIndex += 1;
                continue;
            }

            if (\str_starts_with($trimmedLine, self::MOVE_TO_PREFIX)) {
                $resolvedTarget = self::parseMoveTarget($trimmedLine, $lineIndex, $basePath);

                if (null !== $pendingMoveTarget && $pendingMoveTarget !== $resolvedTarget) {
                    throw new DiffSyntaxException(
                        \sprintf(
                            'line %d conflicting move targets: existing "%s", new "%s"',
                            $lineIndex + 1,
                            $pendingMoveTarget,
                            $resolvedTarget
                        )
                    );
                }

                $pendingMoveTarget = $resolvedTarget;
                $pendingMoveLine = $lineIndex;
                $lineIndex += 1;
                continue;
            }

            $header = self::parseFileHeader($trimmedLine, $lineIndex);

            if (null === $header) {
                throw new DiffSyntaxException(
                    \sprintf(
                        'line %d expected a file header ("*** Add File:", "*** Delete File:", "*** Update File:") but got "%s"',
                        $lineIndex + 1,
                        $rawLine
                    )
                );
            }

            $mode = $header['mode'];
            $path = self::resolvePath($basePath, $header['path']);
            $headerLine = $lineIndex + 1;
            $lineIndex += 1;
            $bodyLines = [];
            $targetPath = null;

            if (null !== $pendingMoveTarget) {
                if (ApplyMode::UPDATE !== $mode) {
                    $moveLine = $pendingMoveLine ?? $lineIndex;

                    throw new DiffSyntaxException(
                        \sprintf(
                            'line %d move marker is only allowed in update sections (target: %s, section: %s, path: %s)',
                            $moveLine + 1,
                            $pendingMoveTarget,
                            $mode->value,
                            $path
                        )
                    );
                }

                $targetPath = $pendingMoveTarget;
                $pendingMoveTarget = null;
                $pendingMoveLine = null;
            }

            while ($lineIndex < $lineCount) {
                $currentRawLine = $lines[$lineIndex];
                $currentTrimmedLine = Text::trim($currentRawLine);

                if (self::END_PATCH === $currentTrimmedLine) {
                    $lineIndex += 1;
                    break;
                }

                if (null !== self::parseFileHeader($currentTrimmedLine, $lineIndex)) {
                    break;
                }

                if (\str_starts_with($currentTrimmedLine, self::MOVE_TO_PREFIX)) {
                    if (ApplyMode::UPDATE !== $mode) {
                        break;
                    }

                    $resolvedTarget = self::parseMoveTarget(
                        $currentTrimmedLine,
                        $lineIndex,
                        $basePath
                    );

                    if (null !== $targetPath && $targetPath !== $resolvedTarget) {
                        throw new DiffSyntaxException(
                            \sprintf(
                                'line %d conflicting move targets: existing "%s", new "%s"',
                                $lineIndex + 1,
                                $targetPath,
                                $resolvedTarget
                            )
                        );
                    }

                    $targetPath = $resolvedTarget;
                    $lineIndex += 1;
                    continue;
                }

                $bodyLines[] = $currentRawLine;
                $lineIndex += 1;
            }

            while ([] !== $bodyLines && '' === $bodyLines[\count($bodyLines) - 1]) {
                \array_pop($bodyLines);
            }

            $operations[] = [
                'mode' => $mode,
                'path' => $path,
                'targetPath' => $targetPath,
                'diffText' => \implode("\n", $bodyLines),
                'headerLine' => $headerLine,
            ];
        }

        if (null !== $pendingMoveTarget) {
            $moveLine = $pendingMoveLine ?? 0;

            throw new DiffSyntaxException(
                \sprintf(
                    'line %d move marker is only allowed in update sections (target: %s)',
                    $moveLine + 1,
                    $pendingMoveTarget
                )
            );
        }

        return $operations;
    }

    /**
     * @return array{mode: ApplyMode, path: string}|null
     */
    private static function parseFileHeader(string $trimmedLine, int $lineIndex): ?array
    {
        if (\str_starts_with($trimmedLine, self::ADD_FILE_PREFIX)) {
            return self::buildHeader(
                $trimmedLine,
                self::ADD_FILE_PREFIX,
                ApplyMode::CREATE,
                $lineIndex
            );
        }

        if (\str_starts_with($trimmedLine, self::DELETE_FILE_PREFIX)) {
            return self::buildHeader(
                $trimmedLine,
                self::DELETE_FILE_PREFIX,
                ApplyMode::DELETE,
                $lineIndex
            );
        }

        if (\str_starts_with($trimmedLine, self::UPDATE_FILE_PREFIX)) {
            return self::buildHeader(
                $trimmedLine,
                self::UPDATE_FILE_PREFIX,
                ApplyMode::UPDATE,
                $lineIndex
            );
        }

        return null;
    }

    /**
     * @return array{mode: ApplyMode, path: string}
     */
    private static function buildHeader(
        string $line,
        string $prefix,
        ApplyMode $mode,
        int $lineIndex
    ): array {
        $path = Text::trim(\substr($line, \strlen($prefix)));

        if ('' === $path) {
            throw new DiffSyntaxException(
                \sprintf(
                    'line %d file path is missing after "%s"',
                    $lineIndex + 1,
                    $prefix
                )
            );
        }

        return ['mode' => $mode, 'path' => $path];
    }

    private static function parseMoveTarget(
        string $trimmedLine,
        int $lineIndex,
        string $basePath
    ): string {
        $target = Text::trim(
            \substr($trimmedLine, \strlen(self::MOVE_TO_PREFIX))
        );

        if ('' === $target) {
            throw new DiffSyntaxException(
                \sprintf(
                    'line %d move target path is missing after "%s"',
                    $lineIndex + 1,
                    self::MOVE_TO_PREFIX
                )
            );
        }

        return self::resolvePath($basePath, $target);
    }

    private static function resolveBasePath(string $basePath): string
    {
        if ('' === $basePath) {
            return '.';
        }

        return $basePath;
    }

    private static function resolvePath(string $basePath, string $path): string
    {
        $path = Text::trim($path);

        if ('' === $path) {
            throw new DiffSyntaxException('file path is missing');
        }

        if (Path::isAbsolute($path)) {
            return $path;
        }

        if ('' === $basePath || '.' === $basePath) {
            return $path;
        }

        $trimmedBasePath = \rtrim($basePath, '/\\');
        $trimmedPath = \ltrim($path, '/\\');

        if ('' === $trimmedBasePath) {
            return \DIRECTORY_SEPARATOR . $trimmedPath;
        }

        return $trimmedBasePath . \DIRECTORY_SEPARATOR . $trimmedPath;
    }

    private static function applyWithContext(
        string $path,
        ?string $targetPath,
        int $sectionLine,
        string $sourceText,
        string $diffText,
        ApplyMode $mode
    ): ApplyDiffResult {
        try {
            return V4A::apply($sourceText, $diffText, $mode);
        } catch (DiffSyntaxException $exception) {
            $targetDescription = null !== $targetPath && $targetPath !== $path
                ? \sprintf(', move target "%s"', $targetPath)
                : '';

            throw new DiffSyntaxException(
                \sprintf(
                    'file "%s"%s (multi-file section starting at patch line %d, %s operation): %s',
                    $path,
                    $targetDescription,
                    $sectionLine,
                    $mode->value,
                    $exception->getMessage()
                ),
                0,
                $exception
            );
        }
    }

    private static function commit(VirtualFileSystem $virtualFileSystem): void
    {
        $states = $virtualFileSystem->states();
        $originals = $virtualFileSystem->originals();
        $writes = [];
        $deletes = [];

        foreach ($states as $path => $state) {
            $original = $originals[$path] ?? [
                'exists' => false,
                'content' => '',
                'mode' => null,
            ];

            if (self::statesEqual($state, $original)) {
                continue;
            }

            if ($state['exists']) {
                $writes[$path] = $state;
            } else {
                $deletes[] = $path;
            }
        }

        if ([] === $writes && [] === $deletes) {
            return;
        }

        $createdDirectories = [];

        try {
            foreach ($writes as $path => $state) {
                self::ensureDirectory(\dirname($path), $createdDirectories);
                AtomicFileWriter::write($path, $state['content'], $state['mode']);
            }

            $filesystem = new Filesystem();

            foreach ($deletes as $path) {
                if (!FS::isFile($path)) {
                    continue;
                }

                try {
                    $filesystem->remove($path);
                } catch (\Throwable $exception) {
                    throw new FileOperationException(
                        \sprintf(
                            'unable to delete file during multi-file commit: %s (reason: %s)',
                            $path,
                            $exception->getMessage()
                        ),
                        0,
                        $exception
                    );
                }
            }
        } catch (\Throwable $exception) {
            $rollbackErrors = self::rollback($originals, $createdDirectories);

            if ([] !== $rollbackErrors) {
                throw new FileOperationException(
                    \sprintf(
                        'multi-file patch failed and rollback was incomplete: %s; rollback errors: %s',
                        $exception->getMessage(),
                        \implode('; ', $rollbackErrors)
                    ),
                    0,
                    $exception
                );
            }

            throw $exception;
        }
    }

    /**
     * @param array<string, array{exists: bool, content: string, mode: int|null}> $originals
     * @param list<string> $createdDirectories
     * @return list<string>
     */
    private static function rollback(array $originals, array $createdDirectories): array
    {
        $errors = [];
        $filesystem = new Filesystem();

        foreach ($originals as $path => $original) {
            try {
                if ($original['exists']) {
                    $currentMode = FS::isFile($path)
                        ? AtomicFileWriter::detectMode($path)
                        : null;
                    $currentContent = FS::isFile($path)
                        ? File::get($path)['result']
                        : null;

                    if (
                        !FS::isFile($path)
                        || $currentContent !== $original['content']
                        || $currentMode !== $original['mode']
                    ) {
                        $ignoredDirectories = [];
                        self::ensureDirectory(\dirname($path), $ignoredDirectories);

                        if (FS::isDir($path)) {
                            throw new FileOperationException(
                                \sprintf('unable to restore file because path is a directory: %s', $path)
                            );
                        }

                        AtomicFileWriter::write(
                            $path,
                            $original['content'],
                            $original['mode']
                        );
                    }

                    continue;
                }

                if (FS::isDir($path)) {
                    throw new FileOperationException(
                        \sprintf('unable to remove directory during rollback: %s', $path)
                    );
                }

                if (FS::isFile($path)) {
                    $filesystem->remove($path);
                }
            } catch (\Throwable $exception) {
                $errors[] = \sprintf('%s: %s', $path, $exception->getMessage());
            }
        }

        for ($index = \count($createdDirectories) - 1; 0 <= $index; $index -= 1) {
            $directory = $createdDirectories[$index];

            if (!FS::isDir($directory)) {
                continue;
            }

            if (!@\rmdir($directory) && FS::isDir($directory)) {
                $errors[] = \sprintf('unable to remove created directory: %s', $directory);
            }
        }

        return $errors;
    }

    /**
     * @param list<string> $createdDirectories
     */
    private static function ensureDirectory(string $directory, array &$createdDirectories): void
    {
        if ('' === $directory || FS::isDir($directory)) {
            return;
        }

        $missingDirectories = [];
        $currentDirectory = $directory;

        while ('' !== $currentDirectory && !FS::isDir($currentDirectory)) {
            $missingDirectories[] = $currentDirectory;
            $parentDirectory = \dirname($currentDirectory);

            if ($parentDirectory === $currentDirectory) {
                break;
            }

            $currentDirectory = $parentDirectory;
        }

        for ($index = \count($missingDirectories) - 1; 0 <= $index; $index -= 1) {
            $missingDirectory = $missingDirectories[$index];

            if (FS::isDir($missingDirectory)) {
                continue;
            }

            if (FS::isFile($missingDirectory)) {
                throw new FileOperationException(
                    \sprintf(
                        'unable to create directory during multi-file commit: %s (directory path is a file)',
                        $missingDirectory
                    )
                );
            }

            if (!\mkdir($missingDirectory, 0777, true) && !FS::isDir($missingDirectory)) {
                throw new FileOperationException(
                    \sprintf(
                        'unable to create directory during multi-file commit: %s',
                        $missingDirectory
                    )
                );
            }

            $createdDirectories[] = $missingDirectory;
        }
    }

    /**
     * @param array{exists: bool, content: string, mode: int|null} $left
     * @param array{exists: bool, content: string, mode: int|null} $right
     */
    private static function statesEqual(array $left, array $right): bool
    {
        if ($left['exists'] !== $right['exists']) {
            return false;
        }

        if (!$left['exists']) {
            return true;
        }

        return $left['content'] === $right['content']
            && $left['mode'] === $right['mode'];
    }
}