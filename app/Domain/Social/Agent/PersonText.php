<?php

namespace App\Domain\Social\Agent;

use App\Domain\Social\SocialPlatforms;

/**
 * The words a PERSON typed (the caption and the headline they edit before accepting). They are not cleaned the way a model's words are: links, e-mail addresses, emoji and #tags the
 * person typed STAY. Only what is unsafe or invisible goes: HTML tags, control characters and zero-width characters; line breaks are made one kind, the ends are trimmed, and the length
 * is limited. Every change the person could notice comes back as a plain sentence, so the answer can say so. The platform rules (length per platform, and so on) are still checked by the
 * post writer when the post is submitted or scheduled.
 */
final class PersonText
{
    /**
     * @return array{text: string, notes: list<string>}
     */
    public static function clean(string $value, int $max = SocialPlatforms::MAX_CHARS): array
    {
        $notes = [];
        $text = str_replace(["\r\n", "\r", "\u{2028}", "\u{2029}"], "\n", $value);

        // Only well-formed tags and comments: "I <3 you" and "a < b" are the person's words and stay.
        $withoutTags = preg_replace(['/<!--.*?-->/su', '/<\/?[A-Za-z][^<>]*>/u'], '', $text);
        if ($withoutTags !== null && $withoutTags !== $text) {
            $notes[] = 'HTML tags were removed from your text.';
            $text = $withoutTags;
        }

        // Control characters, zero-width characters and text-direction overrides. The joiner and non-joiner (emoji and some scripts need them) are kept.
        $visible = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F\x{200B}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2060}-\x{2064}\x{2066}-\x{2069}\x{FEFF}]/u', '', $text);
        if ($visible !== null && $visible !== $text) {
            $notes[] = 'Hidden characters were removed from your text.';
            $text = $visible;
        }

        $text = trim($text);
        if (mb_strlen($text) > $max) {
            $text = rtrim(mb_substr($text, 0, $max));
            $notes[] = "Your text was cut to {$max} characters.";
        }

        return ['text' => $text, 'notes' => $notes];
    }
}
