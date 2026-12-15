<?php

namespace App\Domain\Communication\Template;

/**
 * How many text messages (segments) a text will be billed as, and why. Pure arithmetic on the text: no gateway is asked.
 *
 * TWO ENCODINGS, DECIDED BY THE WHOLE TEXT: if every character is in the GSM 03.38 alphabet the text is GSM-7 (160 characters in one segment, 153 per segment when it has
 * to be split); ONE character outside it (a Gujarati letter, an emoji, a tab, a lower-case ç) turns the whole text into UCS-2 (70 characters in one segment, 67 per segment
 * when split). That cliff is the reason this class exists: a single "ગ" in a 160-character message makes it three messages, and the person writing it should see that
 * before they send.
 *
 * Units: in GSM-7 a character from the extension table (`^ { } \ [ ~ ] | €` and form feed) costs 2 because it is sent as an escape plus the character; in UCS-2 a character
 * costs one UTF-16 code unit, so an emoji costs 2.
 *
 * A split message never cuts one character in half: an escape pair or an emoji that does not fit the room left in a segment starts the next one. The count follows that
 * rule instead of dividing, so it can be one segment higher than total/153 or total/67 and then matches what the carrier bills.
 */
final class SmsCounter
{
    private const GSM_SINGLE = 160;

    private const GSM_PART = 153;

    private const UCS2_SINGLE = 70;

    private const UCS2_PART = 67;

    /** The characters of the GSM 03.38 default alphabet, as code points (the escape position, 0x1B, is not a character). */
    private const BASIC = [
        0x40, 0xA3, 0x24, 0xA5, 0xE8, 0xE9, 0xF9, 0xEC, 0xF2, 0xC7, 0x0A, 0xD8, 0xF8, 0x0D, 0xC5, 0xE5,
        0x394, 0x5F, 0x3A6, 0x393, 0x39B, 0x3A9, 0x3A0, 0x3A8, 0x3A3, 0x398, 0x39E, 0xC6, 0xE6, 0xDF, 0xC9,
        0x20, 0x21, 0x22, 0x23, 0xA4, 0x25, 0x26, 0x27, 0x28, 0x29, 0x2A, 0x2B, 0x2C, 0x2D, 0x2E, 0x2F,
        0x3A, 0x3B, 0x3C, 0x3D, 0x3E, 0x3F, 0xA1, 0xC4, 0xD6, 0xD1, 0xDC, 0xA7, 0xBF, 0xE4, 0xF6, 0xF1, 0xFC, 0xE0,
    ];

    /** The extension table: form feed, ^ { } \ [ ~ ] | and the euro sign. */
    private const EXTENDED = [0x0C, 0x5E, 0x7B, 0x7D, 0x5C, 0x5B, 0x7E, 0x5D, 0x7C, 0x20AC];

    /** @var array<int, int>|null code point => cost in GSM-7 units, built once */
    private static ?array $gsm = null;

    /** @return array{encoding: string, characters: int, segments: int, per_segment: int} */
    public static function count(string $text): array
    {
        $points = self::codePoints($text);

        if ($points === []) {
            return ['encoding' => 'GSM-7', 'characters' => 0, 'segments' => 0, 'per_segment' => self::GSM_SINGLE];
        }

        $units = self::gsmUnits($points);
        if ($units !== null) {
            return self::split('GSM-7', $units, self::GSM_SINGLE, self::GSM_PART);
        }

        // UCS-2 is UTF-16: a character beyond the first plane (an emoji) is two code units.
        return self::split('UCS-2', array_map(static fn (int $point): int => $point > 0xFFFF ? 2 : 1, $points), self::UCS2_SINGLE, self::UCS2_PART);
    }

    /**
     * @param  list<int>  $units  the cost of each character, in the encoding's own unit
     * @return array{encoding: string, characters: int, segments: int, per_segment: int}
     */
    private static function split(string $encoding, array $units, int $single, int $part): array
    {
        $characters = array_sum($units);

        if ($characters <= $single) {
            return ['encoding' => $encoding, 'characters' => $characters, 'segments' => 1, 'per_segment' => $single];
        }

        $segments = 1;
        $room = $part;
        foreach ($units as $cost) {
            if ($cost > $room) {
                $segments++;
                $room = $part;
            }
            $room -= $cost;
        }

        return ['encoding' => $encoding, 'characters' => $characters, 'segments' => $segments, 'per_segment' => $part];
    }

    /** @return list<int>|null the GSM-7 cost of each character, or null when any character is outside the alphabet */
    private static function gsmUnits(array $points): ?array
    {
        if (self::$gsm === null) {
            self::$gsm = [];
            foreach ([...self::BASIC, ...range(0x30, 0x39), ...range(0x41, 0x5A), ...range(0x61, 0x7A)] as $point) {
                self::$gsm[$point] = 1;
            }
            foreach (self::EXTENDED as $point) {
                self::$gsm[$point] = 2;
            }
        }

        $units = [];
        foreach ($points as $point) {
            if (! isset(self::$gsm[$point])) {
                return null;
            }
            $units[] = self::$gsm[$point];
        }

        return $units;
    }

    /** @return list<int> */
    private static function codePoints(string $text): array
    {
        // Bytes that are not valid UTF-8 become '?' first, so a damaged text is still counted instead of failing.
        $characters = preg_split('//u', mb_scrub($text, 'UTF-8'), -1, PREG_SPLIT_NO_EMPTY);

        return array_map(static fn (string $character): int => (int) mb_ord($character, 'UTF-8'), $characters === false ? [] : $characters);
    }
}
