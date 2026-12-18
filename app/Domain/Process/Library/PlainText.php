<?php

namespace App\Domain\Process\Library;

/**
 * Words a person typed, made safe to store: plain text, no markup, no control characters.
 *
 * The screens render every step name and instruction as TEXT (escaped), so markup could never run there. This is the second lock, for any other place the words end up
 * (an e-mail subject, an export, an old Blade page): nothing stored is HTML. It removes markup that is well-formed and known (a `<script>` block, `<b>`, `<img ...>`), and
 * deliberately NOT `strip_tags()`, which takes everything after a stray `<` with it: "Reply in <5 days" and "is x<y?" are sentences, not markup, and must survive whole.
 */
final class PlainText
{
    private const KNOWN_TAGS = 'a|abbr|b|big|blockquote|body|br|button|center|code|div|em|embed|font|form|h[1-6]|head|hr|html|i|iframe|img|input|li|link|meta|object|ol|p|pre|script|select|small|span|strong|style|sub|sup|svg|table|tbody|td|textarea|tfoot|th|thead|tr|u|ul';

    /** One line: markup out, every run of white space one space, trimmed, within `$max` characters. */
    public static function line(?string $text, int $max = 191): string
    {
        $text = self::withoutMarkup((string) $text);
        $text = preg_replace('/\s+/u', ' ', $text) ?? '';

        return mb_substr(trim($text), 0, $max);
    }

    /** Several lines (an instruction): markup out, line breaks kept as "\n", trailing space trimmed, within `$max` characters. */
    public static function block(?string $text, int $max = 8000): string
    {
        $text = self::withoutMarkup(str_replace(["\r\n", "\r"], "\n", (string) $text));
        $text = preg_replace("/[ \t]+\n/", "\n", $text) ?? '';
        $text = preg_replace("/\n{3,}/", "\n\n", $text) ?? '';

        return mb_substr(trim($text), 0, $max);
    }

    private static function withoutMarkup(string $text): string
    {
        $text = preg_replace('#<(script|style)\b[^>]*>.*?</\1\s*>#is', '', $text) ?? $text;
        $text = preg_replace('#</?(?:' . self::KNOWN_TAGS . ')(?:\s[^<>]*)?/?>#i', '', $text) ?? $text;

        return preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $text) ?? $text;
    }
}
