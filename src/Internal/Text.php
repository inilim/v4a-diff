<?php

declare(strict_types=1);

namespace Inilim\V4A\Internal;

/**
 * Unicode-aware text helpers.
 * @internal
 */
final class Text
{
    /**
     * @var array<string, string>
     */
    private const UNICODE_REPLACEMENTS = [
        "\u{2010}" => '-',
        "\u{2011}" => '-',
        "\u{2012}" => '-',
        "\u{2013}" => '-',
        "\u{2014}" => '-',
        "\u{2015}" => '-',
        "\u{2212}" => '-',
        "\u{FF0D}" => '-',
        "\u{2018}" => "'",
        "\u{2019}" => "'",
        "\u{201A}" => "'",
        "\u{201B}" => "'",
        "\u{02BC}" => "'",
        "\u{FF07}" => "'",
        "\u{201C}" => '"',
        "\u{201D}" => '"',
        "\u{201E}" => '"',
        "\u{201F}" => '"',
        "\u{FF02}" => '"',
        "\u{2026}" => '...',
        "\u{00A0}" => ' ',
        "\u{2002}" => ' ',
        "\u{2003}" => ' ',
        "\u{2004}" => ' ',
        "\u{2005}" => ' ',
        "\u{2006}" => ' ',
        "\u{2007}" => ' ',
        "\u{2008}" => ' ',
        "\u{2009}" => ' ',
        "\u{200A}" => ' ',
        "\u{202F}" => ' ',
        "\u{205F}" => ' ',
        "\u{3000}" => ' ',
    ];

    private function __construct()
    {
    }

    public static function normalizeNewlines(string $text): string
    {
        $text = \str_replace(["\\r\\n", "\\n"], "\n", $text);

        return \str_replace("\r\n", "\n", $text);
    }

    public static function trim(string $line): string
    {
        $trimmed = \preg_replace('/^[\s\p{Z}\x{FEFF}]+|[\s\p{Z}\x{FEFF}]+$/u', '', $line);

        if (null !== $trimmed) {
            return $trimmed;
        }

        return \trim($line);
    }

    public static function trimEnd(string $line): string
    {
        $trimmed = \preg_replace('/[\s\p{Z}\x{FEFF}]+$/u', '', $line);

        if (null !== $trimmed) {
            return $trimmed;
        }

        return \rtrim($line);
    }

    public static function collapseSpace(string $line): string
    {
        $collapsed = \preg_replace('/[\s\p{Z}\x{FEFF}]+/u', ' ', $line);

        if (null === $collapsed) {
            $collapsed = $line;
        }

        return self::trim($collapsed);
    }

    public static function normalizeUnicode(string $line): string
    {
        if (\class_exists(\Normalizer::class)) {
            $normalized = \Normalizer::normalize($line, \Normalizer::FORM_C);

            if (\is_string($normalized)) {
                $line = $normalized;
            }
        }

        return \strtr(self::trim($line), self::UNICODE_REPLACEMENTS);
    }

    public static function describeLineForError(
        string $line,
        ?int $focusByte = null,
        int $maxBytes = 160
    ): string {
        $maxBytes = \max(1, $maxBytes);
        $length = \strlen($line);
        $previewStart = 0;

        if ($length > $maxBytes) {
            $focus = $focusByte ?? \intdiv($length, 2);
            $focus = \max(0, \min($length, $focus));
            $previewStart = \max(0, $focus - \intdiv($maxBytes, 2));

            if ($previewStart + $maxBytes > $length) {
                $previewStart = \max(0, $length - $maxBytes);
            }
        }

        $preview = \substr($line, $previewStart, $maxBytes);
        $encoded = \json_encode(
            $preview,
            \JSON_UNESCAPED_SLASHES | \JSON_INVALID_UTF8_SUBSTITUTE
        );

        if (!\is_string($encoded)) {
            $encoded = '"(preview unavailable)"';
        }

        $hex = \bin2hex($preview);
        $previewEnd = $previewStart + \strlen($preview) - 1;
        $range = '';

        if (
            0 !== $previewStart
            || $previewStart + \strlen($preview) < $length
        ) {
            $range = \sprintf(
                ' (preview bytes %d-%d of %d)',
                $previewStart,
                \max($previewStart, $previewEnd),
                $length
            );
        }

        return \sprintf(
            '%s (length: %d byte(s), hex: %s)%s',
            $encoded,
            $length,
            '' === $hex ? '(empty)' : $hex,
            $range
        );
    }

    /**
     * @return list<string>
     */
    public static function splitGraphemes(string $text): array
    {
        if ('' === $text) {
            return [];
        }

        $matches = [];
        $result = \preg_match_all('/\X/u', $text, $matches);

        if (false === $result || 0 === $result) {
            return \str_split($text);
        }

        /** @var list<string> $segments */
        $segments = \array_values($matches[0] ?? []);

        return $segments;
    }
}