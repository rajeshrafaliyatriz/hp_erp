<?php

namespace App\Domain\Social\Agent\Picture;

/**
 * The words sent to a picture model. The text comes from the writer model, so it is cleaned, cut to a safe length, and always ends with the
 * same sentence that asks for a picture without lettering (image models draw gibberish letters, and a post must never carry someone's logo).
 */
final class PicturePrompt
{
    public const SUFFIX = 'No text, no letters, no logos, no watermarks.';

    /** Safe to call twice: a prompt that already ends with the sentence is not given a second copy. */
    public static function finish(string $prompt): string
    {
        $max = max(120, (int) config('social_agent.picture.prompt_max', 600));
        $text = self::clean($prompt);

        if (str_ends_with($text, self::SUFFIX)) {
            $text = rtrim(substr($text, 0, -strlen(self::SUFFIX)));
        }

        $room = $max - strlen(self::SUFFIX) - 1;
        if (mb_strlen($text) > $room) {
            $text = mb_substr($text, 0, $room);
            $space = mb_strrpos($text, ' ');
            if ($space !== false && $space > (int) ($room * 0.6)) {
                $text = mb_substr($text, 0, $space);
            }
            $text = rtrim($text, " \t,;:-");
        }

        return $text === '' ? self::SUFFIX : $text.' '.self::SUFFIX;
    }

    /** One line of plain text: no control characters, no runs of spaces. */
    public static function clean(string $text): string
    {
        $text = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $text) ?? '';
        $text = preg_replace('/\s+/u', ' ', $text) ?? '';

        return trim($text);
    }
}
