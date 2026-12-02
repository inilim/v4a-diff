<div align="center">

# V4A Diff

**Context-anchored diff patch applicator for PHP**

Apply readable patches to strings and files, get structured diffs, and safely perform create, update, delete, and move operations.

[![PHP >= 8.4](https://img.shields.io/badge/PHP-%3E%3D8.4-777BB4?logo=php&logoColor=white)](https://www.php.net/)
[![License: MIT](https://img.shields.io/badge/License-MIT-green.svg)](https://opensource.org/licenses/MIT)

</div>

---

## Table of Contents

- [Features](#features)
- [Requirements](#requirements)
- [Installation](#installation)
- [Quick Start](#quick-start)
- [V4A Format](#v4a-format)
- [Modes](#modes)
- [Public API](#public-api)
- [Diff Generation](#diff-generation)
- [Working with Files](#working-with-files)
- [Results](#results)
- [Diff Refinement](#diff-refinement)
- [Fuzzy Matching](#fuzzy-matching)
- [Errors and Safety](#errors-and-safety)
- [Limitations](#limitations)
- [License](#license)

---

## Features

- **Context-aware application.** Source lines are matched by context, not just by line number.
- **Readable format.** The `+`, `-`, and `@@` anchors are human-readable.
- **Create, update, delete, move.** String API and file API with atomic writes.
- **Diff generation.** Builds a V4A patch from two strings or files.
- **Fuzzy matching.** Tolerates differences in whitespace, Unicode quotes, dashes, and non-breaking spaces.
- **Structured result.** Get the resulting text and a list of lines with `oldLine` and `newLine` numbers.
- **Refiner.** Split replacements into intra-line segments for change highlighting.
- **PHP 8.4+.** Modern strict code, readonly value objects, and the `ApplyMode` enum.

---

## Requirements

- PHP 8.4 or higher.
- Composer.
- For advanced Unicode normalization, the `intl` extension with the `Normalizer` class is recommended. The library continues to work without it.
- For file operations, the source file must exist and the destination directory must be writable. Missing destination directories are created automatically.

---

## Installation

~~~bash
composer require inilim/v4a-diff
~~~

---

## Quick Start

~~~php
<?php

declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use Inilim\V4A\ApplyMode;
use Inilim\V4A\V4A;

$source = "Hello, world!\n";

$diff = <<<'DIFF'
@@ Hello, world!
-Hello, world!
+Hello, V4A!
DIFF;

$result = V4A::apply($source, $diff, ApplyMode::UPDATE);

echo $result->text;
// Hello, V4A!
~~~

`$result->text` contains the resulting text, and `$result->diff` contains a detailed list of change lines.

---

## V4A Format

A patch consists of one or more sections:

~~~text
@@ <anchor>
<prefix><content>
~~~

The following prefixes are supported:

| Prefix | Meaning | Participates in context search |
|---|---|---|
| ` ` | Context line | Yes |
| `-` | Deleted line | Yes, as expected source content |
| `+` | Added line | No |
| Empty line | Empty context line | Yes |

### Anchors and Sections

~~~diff
@@ class Greeter
-class Greeter
+final class Greeter
~~~

- `@@ <anchor>` finds the reference line and applies context starting from the matched position.
- `@@` without text can be used as a section separator.
- The first section may start directly with context, without an anchor.
- For subsequent sections, use an anchor or `@@`.
- `*** End of File` after a section indicates that the context should be searched closer to the end of the file.
- Deleted lines are part of the checked context. Their content must match the source, subject to allowed fuzzy matching.

### Envelope Lines

Compatibility wrappers and headers are recognized and discarded during parsing:

~~~diff
*** Begin Patch
*** Update File: src/Greeter.php
@@ class Greeter
-class Greeter
+final class Greeter
*** End Patch
~~~

The following lines are supported:

- `*** Begin Patch`
- `*** End Patch`
- `*** Add File: <path>`
- `*** Delete File: <path>`
- `*** Update File: <path>`
- `*** Move to: <path>`
- `--- a/<path>`
- `+++ b/<path>`
- `\ No newline at end of file`

> [!IMPORTANT]
> The `*** Add File`, `*** Delete File`, and `*** Update File` headers do not perform automatic routing across multiple files. One call applies a patch to one source. For multi-file patches, iterate over the files yourself and call `V4A::applyFile()` for each file.

---

## Modes

| Mode | String value | String API | File API |
|---|---|---|---|
| `ApplyMode::UPDATE` | `update` | Applies the patch and returns the updated text. | Requires an existing file; writes only if there are changes. |
| `ApplyMode::CREATE` | `create` | Parses the patch from lines prefixed with `+` and creates text from scratch. | Error if the file already exists; creates a new file. |
| `ApplyMode::DELETE` | `delete` | Returns empty text and a diff of deleted lines. | Deletes an existing file. |
| `ApplyMode::MOVE` | `move` | Handled as `UPDATE` at the string level. | Moves the file, applying changes if necessary. |

### UPDATE

~~~php
$result = V4A::apply($source, $diff, ApplyMode::UPDATE);
~~~

### CREATE

~~~php
$result = V4A::applyFile(
    __DIR__ . '/generated/Greeter.php',
    <<<'DIFF'
+<?php
+
+declare(strict_types=1);
+
+final class Greeter
+{
+}
DIFF,
    ApplyMode::CREATE
);
~~~

> [!NOTE]
> All meaningful lines of a create patch must start with `+`. Missing destination directories are created automatically.

### DELETE

~~~php
$result = V4A::applyFile(
    __DIR__ . '/generated/Greeter.php',
    '',
    ApplyMode::DELETE
);

$result->deleted; // true
~~~

In `DELETE` mode, the diff content is ignored: the entire source file is deleted.

### MOVE

Pure move via the `targetPath` parameter:

~~~php
$result = V4A::applyFile(
    __DIR__ . '/src/Legacy.php',
    '',
    ApplyMode::MOVE,
    __DIR__ . '/src/Modern.php'
);
~~~

Move with changes and target specified via `*** Move to:`:

~~~php
$result = V4A::applyFile(
    __DIR__ . '/src/Legacy.php',
    <<<'DIFF'
*** Move to: src/Modern.php
@@ final class Legacy
-final class Legacy
+final class Modern
DIFF,
    ApplyMode::MOVE
);
~~~

If `targetPath` is provided, it takes precedence over `*** Move to:`. If the target is not specified in either place, a `RuntimeException` is thrown.

---

## Public API

### `V4A::apply()`

~~~php
public static function apply(
    ?string $sourceText,
    ?string $diffText,
    ApplyMode|string $mode = ApplyMode::UPDATE
): ApplyDiffResult
~~~

Applies a patch to a string. `null` values are treated as empty strings. The mode can be passed as an enum value or a string: `update`, `create`, `delete`, `move`.

### `V4A::applyString()`

Alias of `V4A::apply()`.

### `V4A::applyFile()`

~~~php
public static function applyFile(
    string $path,
    string $diffText,
    ApplyMode|string $mode = ApplyMode::UPDATE,
    ?string $targetPath = null
): FileApplyResult
~~~

Applies a patch to a file. For `CREATE`, the `$path` parameter is the file to create. For `MOVE`, `$targetPath` specifies the new location.

### `V4A::applyToFile()`

Alias of `V4A::applyFile()`.

### `V4A::refine()`

~~~php
public static function refine(mixed $diffLines): array
~~~

Accepts an array of `DiffLine` and returns a new array of `DiffLine` with populated `segments` for paired replacements. If a non-array is passed, an empty array is returned.

### `V4A::generate()`

~~~php
public static function generate(
    ?string $sourceText,
    ?string $targetText,
    int $contextLines = 3
): string
~~~

Builds a V4A patch that transforms `$sourceText` into `$targetText`. `null` values are treated as empty strings. If the texts are equal, an empty string is returned.

### `V4A::generateString()`

Alias of `V4A::generate()`.

### `V4A::generateFile()`

~~~php
public static function generateFile(
    string $sourcePath,
    string $targetPath,
    ?string $filePath = null,
    int $contextLines = 3
): string
~~~

Reads two files and returns a V4A patch with a `*** Update File:` header. If `$filePath` is not specified, `$sourcePath` is used in the header. If the file contents are equal, an empty string is returned.

### Line Type Constants

~~~php
use Inilim\V4A\DiffLineType;

DiffLineType::ADD;
DiffLineType::DELETE;
DiffLineType::EQUAL;
~~~

---

## Diff Generation

`V4A::generate()` builds a V4A patch from two texts. The patch can be passed to `V4A::apply()`.

~~~php
$source = "Hello, world!\n";
$target = "Hello, V4A!\n";

$patch = V4A::generate($source, $target);

echo $patch;
~~~

For files, use `V4A::generateFile()`:

~~~php
$patch = V4A::generateFile(
    __DIR__ . '/old/Example.php',
    __DIR__ . '/new/Example.php',
    'src/Example.php'
);
~~~

The third parameter sets the path in the `*** Update File:` header. If omitted, the source path is used. If the texts are equal, an empty string is returned. The `$contextLines` parameter controls the number of context lines around changes and defaults to `3`.

---

## Working with Files

`V4A::applyFile()` is a safe filesystem adapter.

- For `UPDATE`, `DELETE`, and `MOVE`, the source file must exist.
- For `CREATE`, the file must not exist.
- For `MOVE`, the target file must not exist if the target differs from the source.
- If `MOVE` is performed to the same path, the change is handled as a regular `UPDATE`.
- Writing is atomic: a temporary file is created in the same directory, then `rename` is performed.
- `fsync` is used when available.
- The permission mode of an existing file is preserved for `UPDATE` and `MOVE`.
- When creating a new file, permissions are computed as `0666 & ~umask()`.
- If deleting the source after a move fails, the library attempts to delete the already-created target copy.
- Missing destination directories are created automatically on write.

Result flags:

- `written` — `true` if the file was written or overwritten.
- `written` — `false` for `UPDATE` with no changes and for `MOVE` to the same path with no changes.
- `deleted` — `true` only for `ApplyMode::DELETE`.
- With `MOVE`, the source file is deleted, but `deleted` remains `false`: `targetPath` indicates the move.

---

## Results

### `ApplyDiffResult`

~~~php
use Inilim\V4A\Types\ApplyDiffResult;

$result = V4A::apply($source, $diff);

$result->text;   // resulting text
$result->diff;   // list<DiffLine>
$result->source; // source text
~~~

The `toArray()` method returns an array:

~~~php
$array = $result->toArray();
~~~

Example structure:

~~~php
[
    'text' => "Hello, V4A!\n",
    'diff' => [
        [
            'type' => 'delete',
            'value' => 'Hello, world!',
            'oldLine' => 1,
            'newLine' => null,
        ],
        [
            'type' => 'add',
            'value' => 'Hello, V4A!',
            'oldLine' => null,
            'newLine' => 1,
        ],
        [
            'type' => 'equal',
            'value' => '',
            'oldLine' => 2,
            'newLine' => 2,
        ],
    ],
    'source' => "Hello, world!\n",
]
~~~

### `DiffLine`

~~~php
use Inilim\V4A\Types\DiffLine;

$line->type;     // add, delete, or equal
$line->value;    // line content
$line->oldLine;  // source line number or null
$line->newLine;  // result line number or null
$line->segments; // null or list<CharSegment>
~~~

### `CharSegment`

~~~php
use Inilim\V4A\Types\CharSegment;

$segment->type;  // add, delete, or equal
$segment->value; // line fragment
~~~

### `FileApplyResult`

~~~php
use Inilim\V4A\Types\FileApplyResult;

$result->result;     // ApplyDiffResult
$result->sourcePath; // source path
$result->targetPath; // target path or null
$result->written;    // bool
$result->deleted;    // bool
~~~

---

## Diff Refinement

The refiner splits consecutive blocks of deletions and additions into intra-line segments. This is useful for highlighting changes in a UI.

~~~php
use Inilim\V4A\V4A;

$result = V4A::apply($source, $diff);
$refined = V4A::refine($result->diff);

foreach ($refined as $line) {
    if (null === $line->segments) {
        continue;
    }

    foreach ($line->segments as $segment) {
        echo $segment->type . ': ' . $segment->value . PHP_EOL;
    }
}
~~~

`refine()` does not change the resulting text. It only augments `DiffLine` with `segments` metadata.

---

## Fuzzy Matching

Exact matching is always checked before fuzzy matching.

The following strategies are used for anchors:

1. Exact match.
2. Trimming leading and trailing whitespace.
3. Unicode normalization and typographic character replacement.

The following strategies are used for context:

1. Exact match.
2. Ignoring trailing whitespace.
3. Collapsing repeated whitespace.
4. Trimming leading and trailing whitespace.
5. Unicode normalization and typographic character replacement.

Unicode normalization helps match:

- various hyphen and dash characters;
- typographic quotes;
- ellipses;
- non-breaking and narrow spaces.

> [!TIP]
> If the file contains repeated lines, add more surrounding context and make the anchor unique. An ambiguous exact anchor may cause a `DiffSyntaxException`.

The `*** End of File` marker makes the library search for context closer to the end of the file first, then fall back to normal search.

---

## Errors and Safety

| Exception | When it occurs |
|---|---|
| `DiffSyntaxException` | Invalid patch syntax, empty section, unknown marker, unmatched context, ambiguous exact anchor. |
| `RuntimeException` | File does not exist, file already exists, no access to directory, failed to create temporary file, failed to move or delete file. |
| `RangeException` | Chunk is out of source bounds or overlaps with an already applied chunk. |
| `ValueError` | An unknown mode string constant was passed to `ApplyMode::from()`. |

`DiffSyntaxException` extends `InvalidArgumentException`:

~~~php
use Inilim\V4A\Exception\DiffSyntaxException;
use Inilim\V4A\V4A;

try {
    V4A::apply($source, $diff);
} catch (DiffSyntaxException $exception) {
    echo $exception->getMessage();
}
~~~

File errors are usually represented by `RuntimeException`:

~~~php
use Inilim\V4A\ApplyMode;
use Inilim\V4A\V4A;

try {
    V4A::applyFile(__DIR__ . '/src/Example.php', $diff, ApplyMode::UPDATE);
} catch (RuntimeException $exception) {
    echo $exception->getMessage();
}
~~~

### File Operation Safety

- Changes are written via a temporary file in the same directory.
- Writing and buffer flushing are performed first, then replacement via `rename`.
- For `MOVE`, an attempt is made to roll back the target copy if deleting the source fails.
- The library creates missing destination directories on write, but does not try to guess the project structure.
- There is no built-in file locking. Use external synchronization for concurrent changes.

---

## Limitations

- One call — one source/document. Multi-file patches are not split automatically.
- `*** Update File`, `*** Add File`, and `*** Delete File` are compatibility headers but do not select the file for you.
- In `DELETE` mode, the diff content is ignored.
- The service line `\ No newline at end of file` is accepted for compatibility and ignored.
- Missing destination directories are created automatically on write.
- There is no built-in file locking.
- Fuzzy matching does not replace business validation of the result. Use sufficient context for repeated sections.

---

## License

The project is distributed under the [MIT](https://opensource.org/licenses/MIT) license.