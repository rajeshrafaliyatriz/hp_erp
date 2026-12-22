<?php

namespace App\Domain\Signals\Support;

/**
 * Text a research tool, a spreadsheet or a person writes in a place box when it found NO place ("Identified from Source", "N/A", "Unknown"). It is not a place, so it is never
 * stored as one: not as words, not as a state, not as a city. ONE list, read by the Outreach Region facet (which never offers it as a region) and by the signals flow's place
 * step (SignalPlace, the gate, the buyer resolver), so the two can never disagree about what is "no place".
 *
 * Seen on the production data (1 Dec 2026, read-only): 4 of 143 signal companies say exactly "Identified from Source". Wrong is worse than missing: such a record stays without a place.
 * A record that names no place still gets the signals flow's India default (country_code IN) from SignalPlace, exactly like one with an empty box.
 */
final class PlacePlaceholders
{
    /** Compared after trimming, lower-casing and collapsing spaces (and ignoring the dots, commas and dashes around a word). @var list<string> */
    public const LIST = ['null', 'n/a', 'na', 'unknown', 'not available', 'not specified', 'not recorded', 'tbd', 'identified from source'];

    /** Is this text a placeholder (or nothing at all)? A real place, a country or a sentence that merely CONTAINS one of these words is not. */
    public static function is(mixed $text): bool
    {
        if (! is_scalar($text)) {
            return true;
        }
        $t = mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', (string) $text)));
        if (in_array($t, self::LIST, true)) {
            return true;
        }
        $t = trim($t, " \t\n\r\0\x0B.,;:-_");   // "N/A." and "- unknown -" are still no place

        return $t === '' || in_array($t, self::LIST, true);
    }

    /** The text as a place word, or null when it is a placeholder or empty. */
    public static function clean(mixed $text): ?string
    {
        if (! is_scalar($text) || self::is($text)) {
            return null;
        }

        return trim((string) preg_replace('/\s+/u', ' ', (string) $text));
    }
}
