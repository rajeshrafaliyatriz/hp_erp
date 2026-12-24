<?php

namespace App\Domain\OrgProfile;

use App\Domain\Signals\Locations\LocationCatalog;
use Closure;

/**
 * THE REGISTERED ADDRESS OF THE ORGANISATION: six parts, and the one text the rest of the product still reads.
 *
 * `org_details.registered_address` (TEXT) stays and is still written, because Onboarding proof, Talent offers, the AI source and the legacy settings page read it as one string. Beside it
 * the six structured columns (CONTRACT 2.4) keep what the screen now asks for as separate boxes. Three rules keep the two from ever disagreeing:
 *
 *   SAVE   the parts arrive      the text is joined FROM them, here, in the order the old screen wrote it. A text sent beside them is ignored.
 *   SAVE   only a text arrives   an old client or the legacy page. The columns are left alone when the text is the one already stored (the client only re-sent it) and emptied when it
 *                                is different, so the parts never go on saying what the text no longer says.
 *   SHOW   the columns are used only while they still join to the stored text; otherwise the text is parsed (RegisteredAddressParser) and the answer says `parsed: true`.
 *
 * While the migration has not run on a host the six columns are not there: SAVE writes the text only and SHOW parses it. Nothing fails.
 */
final class RegisteredAddress
{
    /** The part names the screen uses, each with the column that keeps it. */
    public const COLUMNS = [
        'line1' => 'registered_address_line1',
        'line2' => 'registered_address_line2',
        'city' => 'registered_city',
        'state' => 'registered_state',
        'postal_code' => 'registered_postal_code',
        'country_code' => 'registered_country_code',
    ];

    public function __construct(private readonly RegisteredAddressParser $parser) {}

    /**
     * The validation of the six request keys, to be merged into the profile save's rules. All optional: an old client sends none of them.
     *
     * @return array<string, list<mixed>>
     */
    public static function rules(): array
    {
        return [
            'registered_address_line1' => ['sometimes', 'nullable', 'string', 'max:191'],
            'registered_address_line2' => ['sometimes', 'nullable', 'string', 'max:191'],
            'registered_city' => ['sometimes', 'nullable', 'string', 'max:100'],
            'registered_state' => ['sometimes', 'nullable', 'string', 'max:100'],
            'registered_postal_code' => ['sometimes', 'nullable', 'string', 'max:20', new PostalCodeRule],
            'registered_country_code' => ['sometimes', 'nullable', 'string', 'size:2', self::knownCountry()],
        ];
    }

    /**
     * The parts a request carried, or null when it carried none of the six keys (an old client).
     *
     * @param  array<string, mixed>  $data  the validated request data
     * @return array{line1: ?string, line2: ?string, city: ?string, state: ?string, postal_code: ?string, country_code: ?string}|null
     */
    public static function partsFromInput(array $data): ?array
    {
        $sent = false;
        $parts = [];

        foreach (self::COLUMNS as $part => $column) {
            $sent = $sent || array_key_exists($column, $data);
            $value = array_key_exists($column, $data) ? trim((string) $data[$column]) : '';
            $parts[$part] = $value === '' ? null : ($part === 'country_code' ? strtoupper($value) : $value);
        }

        return $sent ? $parts : null;
    }

    /**
     * The one text, in the order the old screen wrote it - address line 1, line 2, city, state, postal code, country (its name) - with the empty parts left out. Null when all are empty.
     *
     * @param  array<string, mixed>  $parts
     */
    public static function join(array $parts): ?string
    {
        $country = (string) ($parts['country_code'] ?? '');
        $named = $country === '' ? '' : (string) (LocationCatalog::shared()->country($country)['name'] ?? $country);

        $pieces = array_values(array_filter(array_map(
            fn ($piece): string => trim((string) $piece),
            [$parts['line1'] ?? '', $parts['line2'] ?? '', $parts['city'] ?? '', $parts['state'] ?? '', $parts['postal_code'] ?? '', $named]
        ), fn (string $piece): bool => $piece !== ''));

        return $pieces === [] ? null : implode(', ', $pieces);
    }

    /**
     * What the profile save writes for the address: `registered_address` always, and the six columns when this host has them.
     *
     * @param  array<string, mixed>  $data  the validated request data
     * @param  object|null  $stored  the organisation's row as it is now, null when it has none yet
     * @return array<string, mixed>
     */
    public function forSave(array $data, ?object $stored): array
    {
        $parts = self::partsFromInput($data);
        $text = $parts !== null ? self::join($parts) : self::clean($data['registered_address'] ?? null);
        $write = ['registered_address' => $text];

        if (! OrgSchema::hasAddressColumns()) {
            return $write;
        }

        if ($parts !== null) {
            foreach (self::COLUMNS as $part => $column) {
                $write[$column] = $parts[$part];
            }

            return $write;
        }

        // Only a text arrived. The same text as the one stored leaves the parts as they are; a different one empties them.
        if ($stored === null || ! self::same(self::clean($stored->registered_address ?? null), $text)) {
            foreach (self::COLUMNS as $column) {
                $write[$column] = null;
            }
        }

        return $write;
    }

    /**
     * The six parts the profile read returns, and whether they were read from the columns (`parsed: false`) or worked out from the old text (`parsed: true`).
     * Null when the organisation has no profile row. An address that was never entered is six nulls and `parsed: false`.
     *
     * @return array{line1: ?string, line2: ?string, city: ?string, state: ?string, postal_code: ?string, country_code: ?string, parsed: bool}|null
     */
    public function forShow(?object $profile): ?array
    {
        if ($profile === null) {
            return null;
        }

        $text = self::clean($profile->registered_address ?? null);

        if (OrgSchema::hasAddressColumns()) {
            $kept = [];
            foreach (self::COLUMNS as $part => $column) {
                $value = trim((string) ($profile->{$column} ?? ''));
                $kept[$part] = $value === '' ? null : $value;
            }

            // The columns speak only while they still say what the stored text says. A text with nothing to compare (empty) never overrules them.
            if (array_filter($kept, fn (?string $value): bool => $value !== null) !== [] && ($text === null || self::same(self::join($kept), $text))) {
                return $kept + ['parsed' => false];
            }
        }

        if ($text === null) {
            return array_fill_keys(array_keys(self::COLUMNS), null) + ['parsed' => false];
        }

        $parsed = $this->parser->parse($text);
        unset($parsed['confident']);

        return $parsed + ['parsed' => true];
    }

    /** @param  mixed  $text */
    private static function clean($text): ?string
    {
        $text = trim((string) $text);

        return $text === '' ? null : $text;
    }

    /** The same words: case, spaces and the spaces round commas do not count. */
    private static function same(?string $a, ?string $b): bool
    {
        $fold = fn (?string $text): string => mb_strtolower((string) preg_replace('/\s*,\s*/', ',', (string) preg_replace('/\s+/', ' ', trim((string) $text))));

        return $fold($a) === $fold($b);
    }

    /** A rule: the two letters must be a country the product knows (resources/data/locations/countries.json). */
    private static function knownCountry(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            $code = strtoupper(trim((string) $value));

            if ($code !== '' && (LocationCatalog::shared()->country($code)['code'] ?? null) !== $code) {
                $fail('Choose a country from the list.');
            }
        };
    }
}
