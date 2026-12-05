# V4A Diff Format Specification

## 1. Introduction

V4A (Version 4 Anchored) is a context-anchored diff format designed for LLM tool calling and programmatic file editing. Instead of relying on line numbers, V4A hunks use textual anchors (`@@`) and context lines (space, `-`, `+` prefixes) to locate and apply changes, making patches resilient to file modifications between turns.

The format is used by OpenAI's `apply_patch` tool and is implemented in various languages, including the PHP package `inilim/v4a-diff`. This specification defines the syntax, semantics, and application behavior of V4A, noting where the PHP implementation (`inilim/v4a-diff`) aligns with or intentionally diverges from OpenAI's reference behavior.

## 2. Terminology

- **Patch**: A text document containing one or more sections of changes.
- **Section**: A block of a patch consisting of optional anchor lines, context lines, and changed lines.
- **Anchor**: A line starting with `@@` that serves as a search hint. Anchors are advisory and need not be unique.
- **Context**: Lines that must be present in the source text for a patch to apply successfully. Context includes space-prefixed lines and deleted (`-`) lines. Added (`+`) lines are never used for context verification.
- **Added line**: A line starting with `+` that will be inserted into the result.
- **Deleted line**: A line starting with `-` that must be removed from the source. Deleted lines also participate in context matching.
- **Mode**: The application mode: `update`, `create`, `delete`, or `move`.

## 3. Syntax

### 3.1 Overall Structure

A patch consists of one or more sections. Each section may contain:

- one or more anchor lines (optional);
- context lines (starting with a space or a raw empty line);
- deleted lines (starting with `-`);
- added lines (starting with `+`);
- an optional `*** End of File` marker.

Sections may be wrapped in an optional `*** Begin Patch` … `*** End Patch` envelope.

### 3.2 Line Prefixes

| Prefix | Meaning | Participates in context search |
|--------|---------|--------------------------------|
| space  | Context line | Yes |
| `-`    | Deleted line | Yes (as expected source content) |
| `+`    | Added line | No |
| empty (no prefix) | Empty context line (in update mode) | Yes |

In `create` mode, every meaningful line must start with `+`. A line containing only `+` represents an empty line in the new file.

### 3.3 Anchors

An anchor is specified as:

```
@@ <anchor text>
```

or simply `@@` (bare anchor). An anchor is searched in the source text starting from the current cursor position. The matching priority is:

1. Exact line equality.
2. Trimmed equality (leading/trailing whitespace ignored).
3. Unicode-normalized equality.
4. Prefix fallback (if no full-line equality is found).

Anchors are **advisory**, not mandatory. A missing anchor may be tolerated when only one anchor marker is present and the anchor is advisory. However, in a **stacked anchor group** (consecutive `@@` lines), every non-empty anchor must match; otherwise a `DiffSyntaxException` is thrown.

Multiple consecutive `@@` lines form a **stacked anchor group**. Each non-empty anchor narrows the search region before context matching begins.

### 3.4 Context Matching

The context of a section consists of all space-prefixed lines and all deleted (`-`) lines. Added lines do not participate.

Context matching is performed from the position found by the anchor (or from the current cursor if no anchor exists). The following strategies are tried in order:

1. Exact line equality.
2. Ignoring trailing whitespace.
3. Collapsing repeated whitespace.
4. Trimming leading and trailing whitespace.
5. Unicode normalization and typographic character replacement.

The first successful strategy wins, and within a strategy the earliest matching position is used.

### 3.5 `*** End of File` Marker

If a `*** End of File` marker follows a section, the matcher first attempts to find the context in a window near the end of the source text. If that fails, it falls back to the normal forward search with an additional fuzzy penalty.

### 3.6 Envelope Headers

The following envelope lines are recognized and discarded (or used for routing in the multi-file API):

- `*** Begin Patch`
- `*** End Patch`
- `*** Add File: <path>`
- `*** Delete File: <path>`
- `*** Update File: <path>`
- `*** Move to: <path>`
- `--- a/<path>`
- `+++ b/<path>`
- `\ No newline at end of file` (accepted and ignored)

In the single-source API (`V4A::apply()`, `V4A::applyFile()`), these headers are treated as compatibility wrappers and do not route across multiple files. The multi-file API (`V4A::applyFiles()`) uses them for routing.

## 4. Modes

The following modes are defined:

- `update`: Modify existing text or a file.
- `create`: Build new text or a new file from `+` lines.
- `delete`: Remove an entire file (diff content ignored).
- `move`: Move a file, optionally with changes (file API only; in the string API `move` is treated as `update`).

### 4.1 UPDATE

- **String API**: Parses an update patch and applies hunks to the source. Returns updated text and a structured diff.
- **File API**: The source file must exist. The file is written only if the resulting text differs from the original. Existing permissions are preserved.

### 4.2 CREATE

- **String API**: Builds text from lines prefixed with `+`. The source text is not used to compute the result. A line containing only `+` creates an empty line. Raw empty lines are not valid create content in the string parser.
- **File API**: The target file must not exist. The destination directory must already exist and be writable for single-file creation. The file is created even if the generated text is empty. `written` is `true`.

### 4.3 DELETE

- **String API**: The diff content is ignored. The entire source text is represented as deleted lines. The resulting text is an empty string.
- **File API**: The source file must exist. The entire file is deleted. `written` is `false`, `deleted` is `true`.

### 4.4 MOVE

- **String API**: `move` is handled as `update`. A `*** Move to:` line is discarded as an envelope header.
- **File API**: The source file must exist. The patch is applied as an update. The file is moved to a target path. The target path is resolved from `$targetPath` if provided, otherwise from the first `*** Move to:` line. If neither source provides a target, `FileOperationException` is thrown. If the target equals the source path, the operation is performed as an update. If the target differs, the target file must not exist, and the destination directory must exist and be writable for the single-file API. `written` is `true` when a different target path is used; `deleted` remains `false` for a move.

## 5. File Routing (Multi-file API)

The multi-file API (`V4A::applyFiles()`) routes patch sections by file headers.

Supported routing headers:

- `*** Add File: path` — creates a file from `+` lines.
- `*** Delete File: path` — deletes a file (body ignored).
- `*** Update File: path` — applies following hunks to an existing file.
- `*** Move to: path` — moves the file updated by the current `*** Update File:` section.

Canonical form for a move:

```
*** Update File: src/Old.php
*** Move to: src/New.php
@@ final class Old
-final class Old
+final class New
```

A compatibility form with the move marker before the update header is also accepted.

**Rules**:

- A move marker is only valid with an update section.
- A conflicting duplicate move target raises `DiffSyntaxException`.
- A move marker with no following update section raises `DiffSyntaxException`.
- A move marker attached to an add or delete section raises `DiffSyntaxException`.
- If the target equals the source, the operation behaves like UPDATE.
- If the target differs, the target must not exist in the current virtual filesystem state.
- The source file mode is preserved for the target.
- `written` is `true` for a different target; `deleted` is `false` for a move.

All operations are parsed and validated in memory before any disk write. A virtual filesystem tracks the effects of earlier operations for later ones. The final commit writes changed and created files, creates missing directories, and deletes files (writes before deletes). Rollback is best-effort and not an OS-level transaction.

## 6. Matching Details

### 6.1 Anchor Matching Priority

1. Exact equality.
2. Trimmed equality.
3. Unicode-normalized equality.
4. Prefix fallback.

Anchor ambiguity is not checked and never raises an error. The first occurrence at or after the cursor is selected, and the hunk context is verified from that position.

### 6.2 Context Matching Priority

1. Exact line equality.
2. Ignoring trailing whitespace.
3. Collapsing repeated whitespace.
4. Trimming leading and trailing whitespace.
5. Unicode normalization and typographic character replacement.

The first successful strategy wins; within one strategy the earliest match wins.

### 6.3 Fuzzy Matching

Fuzzy matching tolerates differences in:

- trailing whitespace;
- repeated whitespace;
- leading and trailing whitespace;
- typographic quotes;
- typographic dashes;
- ellipsis characters (three periods);
- non-breaking and narrow spaces;
- various Unicode space variants;
- Unicode normalization forms when the `intl` extension is available.

Exact matching is always tried before fuzzy matching. Fuzzy matching does not replace business-level validation.

### 6.4 `*** End of File`

The `*** End of File` marker prioritizes a match near the end of the source. If no match is found there, the normal forward search is attempted with an additional fuzzy penalty.

## 7. Line Endings and Trailing Newlines

The library normalizes actual CRLF line endings to LF. Parsed source text, patch results, and result text use LF. The resulting text never intentionally preserves CRLF byte-for-byte. This intentionally differs from OpenAI's `applyDiff` behavior, which preserves CRLF byte-for-byte.

Text is split with `explode("\n", $text)`. A trailing newline in the input creates a final empty line in the line array. Result text is rebuilt with `implode("\n", $outputLines)`. The library does not automatically append or remove a trailing newline. To create an empty line in create mode, include a `+` line. To create a final trailing newline in create mode, include a final `+` line after the last content line.

## 8. Structured Diff Output

The `ApplyDiffResult` object contains:

- `text`: the resulting text;
- `diff`: an array of `DiffLine` objects;
- `source`: the normalized source text.

A `DiffLine` has:

- `type`: `add`, `delete`, or `equal`;
- `value`: line content without the diff prefix;
- `oldLine`: one-based source line number or `null`;
- `newLine`: one-based result line number or `null`;
- `segments`: `null` or an array of `CharSegment`.

Line numbers are one-based. Equal lines have both numbers. Deleted lines have `oldLine` and `null` for `newLine`. Added lines have `null` for `oldLine` and `newLine`.

## 9. Diff Refinement

`V4A::refine()` processes an array of `DiffLine` objects to add intra-line `segments` for highlighting. It pairs consecutive deletions followed by consecutive additions, splits the paired lines into grapheme-level segments, and detects common prefixes and suffixes. The resulting text is not changed; only `segments` are augmented.

`CharSegment` types are: `add`, `delete`, `equal`.

## 10. Exceptions

All custom library exceptions extend `Inilim\V4A\Exception\V4AException` (which extends `RuntimeException`).

- `DiffSyntaxException`: invalid patch syntax, empty section, unknown marker, unmatched context, missing required stacked anchor, move marker misuse, conflicting move targets.
- `FileOperationException`: filesystem and operation failures (source missing, target exists, directory missing, read/write/delete failure, move target missing, failed multi-file transaction, incomplete rollback).
- `DiffRangeException`: chunk starts beyond source line count or overlaps with an already applied chunk.
- `InvalidApplyModeException`: invalid string mode supplied through the public API.

## 11. Safety and Limitations

### 11.1 Single-file Safety

Single-file writes are atomic. A temporary file is created in the destination directory, flushed, synced when available, chmodded, and renamed over the destination. The temporary file is removed on failure.

### 11.2 Multi-file Safety

Multi-file changes are prepared in memory first. The final commit writes changed and created files, creates missing directories, and removes deleted files after writes. Rollback is best-effort and not an OS-level transaction. No built-in file locking is provided; use external synchronization for concurrent changes.

### 11.3 Directory Rules

- **Single-file API**: CREATE requires the destination directory to exist and be writable. MOVE to a different path requires the destination directory to exist and be writable. UPDATE writes only when content changes and requires the source file. DELETE requires the source file.
- **Multi-file API**: Missing destination directories are created automatically during commit. Dry-run does not create directories.
- **Patch file extraction API** (`extractFiles()`): Does not read or check the filesystem. Does not require the base path, source paths, or target paths to exist.

### 11.4 Dry-run Behavior

Dry-run validates parsing and in-memory application but does not write, delete, move, or create directories. It still reads source files, checks existence and destination directories, parses patches, computes resulting text and structured diffs, and returns planned result flags. Commit-time filesystem errors (permission changes, concurrent modifications, rename failures) are outside preview.

## 12. Differences Between `inilim/v4a-diff` and OpenAI's Reference

### 12.1 Line Endings

`inilim/v4a-diff` normalizes line endings to LF. OpenAI's `applyDiff` preserves CRLF byte-for-byte. This is an intentional divergence in the PHP library.

### 12.2 Single-source vs Multi-file

In `inilim/v4a-diff`, `V4A::apply()` and `V4A::applyFile()` treat file routing headers (`*** Add File:`, `*** Delete File:`, `*** Update File:`, `*** Move to:`) as compatibility wrappers and do not route across multiple files. Use `V4A::applyFiles()` for automatic multi-file routing.

### 12.3 Move Marker Position

The canonical position for `*** Move to:` is directly after `*** Update File:`. For compatibility with patch producers that place the move marker first, a `*** Move to:` line immediately before an `*** Update File:` header is also accepted by `inilim/v4a-diff` and applies to that following update section.

### 12.4 Fuzzy Matching

Both OpenAI's reference and `inilim/v4a-diff` support fuzzy matching (exact, whitespace-tolerant, Unicode-normalized). The PHP library's specific strategy order is documented in Section 6.2. Fuzzy matching does not replace business validation.

### 12.5 Anchor Ambiguity

Repeated anchor text never raises an ambiguity error in `inilim/v4a-diff` or in OpenAI's reference. The first occurrence at or after the cursor is used, and the context block decides the final position.

## 13. Practical Patch Authoring Guide

1. Choose the correct API: `V4A::apply()` for a string, `V4A::applyFile()` for a single file, `V4A::applyFiles()` for multi-file patches, `V4A::extractFiles()` for inspection without filesystem access.
2. Choose the correct mode: `UPDATE`, `CREATE`, `DELETE`, or `MOVE`.
3. Prefer multi-file headers for multi-file work.
4. Use a distinctive anchor and sufficient context lines for reliability.
5. Include deleted lines with `-`, added lines with `+`, and unchanged context lines with a leading space.
6. For an empty context line, use a line containing one space or a raw empty line in update mode.
7. For an empty added line, use `+`. For an empty deleted line, use `-`.
8. In create mode, every content line must start with `+`.
9. Do not place raw empty lines inside an add-file body except as ignored trailing separators.
10. Place `*** Move to:` directly after `*** Update File:` when possible.
11. Use `*** End of File` only when the edit targets the end of the file.
12. Preview with `previewFile()` or `previewFiles()` before committing high-impact changes.
13. Remember that line endings are normalized to LF in `inilim/v4a-diff`.
14. Use `extractFiles()` for a filesystem-free list of affected paths.

## 14. References

- OpenAI Apply Patch Documentation: https://platform.openai.com/docs/guides/tools-apply-patch
- V4A-Diff schema for `apply_patch` tool calling: https://github.com/NeaByteLab/V4A-Diff/blob/HEAD/schema/README.md
- V4A context-anchored diff description (NeaByteLab/V4A-Diff): https://github.com/NeaByteLab/V4A-Diff
- `inilim/v4a-diff` project files (llms.txt, readme.md) — source for PHP implementation behavior.