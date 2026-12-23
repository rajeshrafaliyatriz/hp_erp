<?php

namespace App\Domain\Releases;

use InvalidArgumentException;

/**
 * The pull request numbers a line came from, kept for platform owners ("hp_erp#677 g2gv0#472"; CONTRACT.md section 4).
 *
 * Stored as space-separated tokens, each `hp_erp#<1 to 6 digits>` or `g2gv0#<1 to 6 digits>`. What a person types may separate them with spaces, tabs, new lines or commas; the stored
 * text always uses single spaces, and a number written twice is kept once. Anything else (a link, a word, `HP_ERP#1`, `hp_erp#0001234`) is refused: this is a reference, not a note.
 */
final class ReleaseRefs
{
    public const TOKEN = '/\A(hp_erp|g2gv0)#[0-9]{1,6}\z/';

    /**
     * @return string|null the normalised text, or null when nothing was given
     *
     * @throws InvalidArgumentException a plain-words message when a token is not a pull request number
     */
    public static function normalise(string $raw): ?string
    {
        $tokens = preg_split('/[\s,]+/u', trim($raw), -1, PREG_SPLIT_NO_EMPTY);

        if ($tokens === false) {
            // not valid text: refused, never silently turned into "no references"
            throw new InvalidArgumentException('Write pull request numbers like hp_erp#677 or g2gv0#472, separated by spaces');
        }

        if ($tokens === []) {
            return null;
        }

        $seen = [];

        foreach ($tokens as $token) {
            if (preg_match(self::TOKEN, $token) !== 1) {
                throw new InvalidArgumentException('Write pull request numbers like hp_erp#677 or g2gv0#472, separated by spaces');
            }

            $seen[$token] = true;
        }

        return implode(' ', array_keys($seen));
    }
}
