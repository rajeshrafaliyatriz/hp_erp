<?php

namespace App\Domain\Social\Agent;

/**
 * The hashtags a PERSON chose (the accept step), kept exactly as they typed them: the list is only made safe, never judged and never topped up.
 * What the model wrote goes through PostWriter's own rules (3 to 8, no generic ones, filled up to 3); this class is never used for it.
 */
final class HashtagList
{
    public const MAX = 8;

    /**
     * A leading # and every character that is not an ASCII letter or digit are removed; each tag is 2 to 30 characters; no repeats (letters of any case); the first 8, in the
     * order and the spelling the person gave. No generic-tag filter and no refill: an empty list means no hashtags, one tag stays one tag.
     *
     * @param  array<int, mixed>  $tags
     * @return list<string> each like "#FeeManagement"
     */
    public static function sanitize(array $tags): array
    {
        $out = [];
        foreach ($tags as $tag) {
            if (! is_scalar($tag)) {
                continue;
            }
            $body = preg_replace('/[^A-Za-z0-9]/', '', (string) $tag) ?? '';
            if (strlen($body) >= 2 && strlen($body) <= 30 && ! isset($out[strtolower($body)])) {
                $out[strtolower($body)] = '#' . $body;
            }
        }

        return array_slice(array_values($out), 0, self::MAX);
    }

    /**
     * Whether making the list safe changed or dropped something the person typed (a leading # and spaces around a tag are not changes), so the answer can say so.
     *
     * @param  array<int, mixed>  $typed
     * @param  list<string>  $kept  what sanitize() returned
     */
    public static function changed(array $typed, array $kept): bool
    {
        $wanted = [];
        foreach ($typed as $tag) {
            $plain = ltrim(trim(is_scalar($tag) ? (string) $tag : ''), '#');
            if ($plain !== '') {
                $wanted[] = $plain;
            }
        }

        return $wanted !== array_map(fn (string $tag) => ltrim($tag, '#'), $kept);
    }
}
