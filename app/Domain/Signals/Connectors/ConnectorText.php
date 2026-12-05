<?php

namespace App\Domain\Signals\Connectors;

/** HTML to plain text for connectors that receive markup (feeds, inbound email). Nothing is executed or fetched: tags are removed, entities decoded, whitespace folded. */
final class ConnectorText
{
    public static function fromHtml(string $html, int $maxChars = 20000): string
    {
        // Drop the content of elements that are never prose, then turn block ends into line breaks before the tags are stripped.
        $html = (string) preg_replace('#<(script|style|head|noscript|template|iframe|object|svg)\b[^>]*>.*?</\1\s*>#is', ' ', $html);
        $html = (string) preg_replace('#<!--.*?-->#s', ' ', $html);
        $html = (string) preg_replace('#<\s*br\s*/?>|</\s*(p|div|li|h[1-6]|tr|blockquote|section|article)\s*>#i', "\n", $html);
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = (string) preg_replace('/[^\P{C}\n]+/u', ' ', $text);   // control characters out, newlines kept
        $text = (string) preg_replace('/[ \t\x{00A0}]+/u', ' ', $text);
        $text = (string) preg_replace('/ ?\n ?/', "\n", $text);
        $text = trim((string) preg_replace('/\n{3,}/', "\n\n", $text));

        return mb_substr($text, 0, $maxChars);
    }

    /** An ISO-8601 date for a feed / email date string, or null when it cannot be read (a date is never invented). */
    public static function isoDate(mixed $value): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }
        try {
            $date = \Illuminate\Support\Carbon::parse(trim($value));
        } catch (\Throwable) {
            return null;
        }

        return $date->year >= 1990 && $date->lte(now()->addDay()) ? $date->toIso8601String() : null;
    }
}
