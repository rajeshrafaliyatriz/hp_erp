<?php

namespace App\Domain\OrgProfile;

/**
 * THE OLD REGISTERED ADDRESS, READ BACK INTO ITS PARTS.
 *
 * Until the structured columns existed, an organisation's registered address was one text. The screen joined what a person typed in the order
 *
 *     address line 1, address line 2, city, state, postal code, country
 *
 * and dropped every box that was left empty, so the text carries no marker of which box a piece came from. The screen then split it back by POSITION, which is how a text with no
 * second line ("12 Ring Road, Adajan Patiya, Surat, Gujarat") showed "Adajan Patiya" as the City, "Surat" as the State and "Gujarat" as the Postal code.
 *
 * This reads it from the RIGHT, the one end that is always in the same order, and believes only what the geo master confirms:
 *
 *   1. an optional country (named, or its code)                  Surat, Gujarat, 395009, India
 *   2. an optional postal code (six digits in India)             Surat, Gujarat, 395009
 *   3. the STATE - the anchor. No state the master knows: not confident, nothing is split.
 *   4. the CITY just before the state, only when the master knows it inside that state. A word it does not know stays in the address lines: a place is never invented.
 *   5. whatever is left is the address lines: one piece is line 1; two are line 1 and line 2; more are line 1 (all but the last) and line 2 (the last).
 *
 * "Not confident" is an answer, not an error: the whole text goes in line 1 and every other part is null, so the person sees their own words and sets the parts themselves.
 * Nothing is lost either way: the parts always join back to the same words.
 *
 * Pure: it asks `AddressPlaces` and touches nothing else, so it is tested without a database.
 */
final class RegisteredAddressParser
{
    /** A six-digit Indian PIN: it never starts with 0 and is not part of a longer number. */
    private const PIN = '(?<!\d)[1-9]\d{5}(?!\d)';

    /** What stands between a place and its PIN when they share a piece: spaces, a dash of any length, a colon. */
    private const JOIN = '[\s\-\x{2013}\x{2014}:]*';

    public function __construct(private readonly AddressPlaces $places) {}

    /**
     * @return array{line1: ?string, line2: ?string, city: ?string, state: ?string, postal_code: ?string, country_code: ?string, confident: bool}
     */
    public function parse(?string $address): array
    {
        $flat = str_replace(["\r\n", "\r", "\n"], ', ', (string) $address);
        $text = trim((string) (preg_replace('/\s+/u', ' ', $flat) ?? $flat));   // text that is not valid UTF-8 is kept as it is, never turned into nothing

        if ($text === '') {
            return $this->empty();
        }

        $pieces = array_values(array_filter(array_map('trim', explode(',', $text)), fn (string $piece): bool => $piece !== ''));

        if ($pieces === []) {
            return $this->empty();   // nothing but separators
        }

        if (! $this->places->ready()) {
            return $this->unsure($text);
        }

        $at = count($pieces) - 1;
        $country = null;
        $postal = null;

        // 1. the country, when the last piece names one
        $named = $this->places->country($pieces[$at]);
        if ($named !== null) {
            $country = $named;
            $at--;
        }

        // 2. the postal code: a piece of its own, or at the end of the piece that holds the state ("Gujarat 395009", "Surat - 395009")
        if ($at >= 0) {
            [$rest, $found] = $this->takePostal($pieces[$at], $country);
            if ($found !== null && $rest === '') {
                $postal = $found;
                $at--;
            } elseif ($found !== null) {
                $postal = $found;
                $pieces[$at] = $rest;
            }
        }

        // 3. the state is the anchor
        if ($at < 0) {
            return $this->unsure($text);
        }
        $lookIn = $country ?? 'IN';   // text with no country is read against India, where the product's data is
        $state = $this->places->state($pieces[$at], $lookIn);
        if ($state === null) {
            return $this->unsure($text);
        }
        $at--;

        // 4. the city, only when the master knows it inside that state; its piece may carry the postal code ("Surat 395009, Gujarat")
        $city = null;
        if ($at >= 0) {
            $candidate = $pieces[$at];
            $carried = null;
            if ($postal === null) {
                [$rest, $carried] = $this->takePostal($candidate, $country);
                $candidate = $carried !== null ? $rest : $candidate;
            }
            $known = $candidate === '' ? null : $this->places->city($candidate, $state, $lookIn);
            if ($known !== null) {
                $city = $known;
                $postal ??= $carried;
                $at--;
            } elseif ($carried !== null && $candidate === '') {
                $postal = $carried;   // the piece was only a postal code
                $at--;
            }
        }

        // 5. what is left is the address
        $lines = array_slice($pieces, 0, $at + 1);
        $line1 = null;
        $line2 = null;
        if (count($lines) === 1) {
            $line1 = $lines[0];
        } elseif (count($lines) >= 2) {
            $line2 = array_pop($lines);
            $line1 = implode(', ', $lines);
        }

        return [
            'line1' => $line1,
            'line2' => $line2,
            'city' => $city,
            'state' => $state,
            'postal_code' => $postal,
            'country_code' => $country ?? $lookIn,
            'confident' => true,
        ];
    }

    /**
     * A postal code out of a piece of text: [what is left of the piece, the code], the code null when there is none.
     *
     * India: six digits, alone or at either end of the piece. Another country: only a whole piece that looks like a code (up to 12 characters, at least one digit), because a
     * rule for every country's format is not something to guess at.
     *
     * @return array{0: string, 1: ?string}
     */
    private function takePostal(string $piece, ?string $country): array
    {
        $piece = trim($piece);

        if ($country !== null && $country !== 'IN') {
            return preg_match('/^(?=.*\d)[A-Za-z0-9][A-Za-z0-9 \-]{1,11}$/', $piece) === 1 ? ['', $piece] : [$piece, null];
        }

        if (preg_match('/^'.self::PIN.'$/', $piece) === 1) {
            return ['', $piece];
        }
        if (preg_match('/^(.*?)'.self::JOIN.'('.self::PIN.')$/u', $piece, $m) === 1) {
            return [trim($m[1]), $m[2]];
        }
        if (preg_match('/^('.self::PIN.')'.self::JOIN.'(.+)$/u', $piece, $m) === 1) {
            return [trim($m[2]), $m[1]];
        }

        return [$piece, null];
    }

    /** @return array{line1: ?string, line2: ?string, city: ?string, state: ?string, postal_code: ?string, country_code: ?string, confident: bool} */
    private function unsure(string $text): array
    {
        return ['line1' => $text, 'line2' => null, 'city' => null, 'state' => null, 'postal_code' => null, 'country_code' => null, 'confident' => false];
    }

    /** @return array{line1: ?string, line2: ?string, city: ?string, state: ?string, postal_code: ?string, country_code: ?string, confident: bool} */
    private function empty(): array
    {
        return ['line1' => null, 'line2' => null, 'city' => null, 'state' => null, 'postal_code' => null, 'country_code' => null, 'confident' => false];
    }
}
