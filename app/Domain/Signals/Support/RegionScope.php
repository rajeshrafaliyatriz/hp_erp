<?php

namespace App\Domain\Signals\Support;

use App\Domain\Geo\GeoCatalog;
use App\Domain\Geo\GeoZones;
use App\Domain\Signals\Locations\LocationCatalog;

/**
 * The geography one Generate Signals request is limited to: up to five places, each a country, a country + state/province, a country + state + city, or (India only) a ZONE.
 * Request-scoped: it never overrides who is asking (organisation, product, permissions).
 *
 * No network. The database is read ONLY for a zone (its states come from the geography tables, which must be set up on this host); every other place is checked against the shipped
 * location files alone, with no database and no application, exactly as it always was. Two jobs:
 *  - turn what a client sent into a validated, normalised scope (or null = "All Regions", the existing behaviour), refusing anything inconsistent;
 *  - say, for one candidate and the text of the source it was read from, whether that source ITSELF names the requested place.
 *
 * What a place may carry (Docs/agentic-crm/briefs/GEO-CONTRACT.md, part 2.4):
 *   country, state, city      names, as before.
 *   country_code, state_code, city_id   the location catalogue's own codes (the Countries States Cities database); `city_id` here is the DATASET's id, as it always was.
 *   zone                      a zone code (north, central, east, west, south, north_east) with India and no state or city: "every state of that zone". It counts as ONE place
 *                             against the cap of five, is stored on runs as `zone`, and matches a signal that names ANY state of the zone.
 *
 * What is STORED is the identity of a selection (selections()): {country, state, city}, and for a zone {country, state: null, city: null, zone}. A state or city place is never
 * given any other field, so the stored text, the run's scope key and the signals already found keep matching what is asked for. Our own ids (geo_states.id, geo_cities.id) do not
 * travel in a request and are not added here: the signal rows carry their own state_id / city_id.
 *
 * Location is never inferred from a website's country domain, a news outlet's home city or the model's guess: only text that is in the source counts.
 */
final class RegionScope
{
    public const MAX_SELECTIONS = 5;
    public const MAX_NAME = 80;

    /**
     * @param list<array<string, mixed>> $selections  the places by canonical name: this shape is what runs and opportunities store and are matched by, so it never gains fields:
     *                                                 {country, state, city}, and for a zone place also `zone`
     * @param list<array<string, mixed>> $structured  the same places with the location catalogue's codes (country_code, state_code, city_id, verified, source); a zone place carries `zone`
     */
    private function __construct(private readonly array $selections, private readonly array $structured = [])
    {
    }

    /**
     * @param  mixed  $input  null / [] / 'all' = All Regions (returns null); otherwise a list of {country, state?, city?} or {country, zone}
     *
     * @throws RegionInvalid with a message per problem
     */
    public static function fromInput(mixed $input): ?self
    {
        if ($input === null || $input === [] || $input === '' || $input === 'all') {
            return null;
        }
        if (! is_array($input) || ! array_is_list($input)) {
            throw new RegionInvalid(['regions: send a list of places, or nothing for All Regions']);
        }
        if (count($input) > self::MAX_SELECTIONS) {
            throw new RegionInvalid(['regions: choose at most ' . self::MAX_SELECTIONS . ' places']);
        }

        $problems = [];
        $out = [];
        $structured = [];
        $seen = [];
        $catalog = LocationCatalog::shared();
        foreach ($input as $i => $item) {
            $n = $i + 1;
            if (! is_array($item)) {
                $problems[] = "region {$n}: must be an object with a country";

                continue;
            }
            // A zone is its own kind of place: it stands for every state of the zone, so it takes no state and no city.
            if (isset($item['zone']) && $item['zone'] !== '') {
                $zone = self::zonePlace($item, $n, $problems);
                if ($zone !== null && ! isset($seen['zone|' . $zone[0]['zone']])) {
                    $seen['zone|' . $zone[0]['zone']] = true;
                    $out[] = $zone[0];
                    $structured[] = $zone[1];
                }

                continue;
            }
            // The location catalogue's own codes, when the client sent them (a place picked from the Country > State > City lists; `city_id` is the DATASET's id).
            $code = fn (string $k, string $pattern): ?string => isset($item[$k]) && is_string($item[$k]) && preg_match($pattern, trim($item[$k])) === 1 ? trim($item[$k]) : null;
            $countryCode = $code('country_code', '/^[A-Za-z]{2}$/');
            $stateCode = $code('state_code', '/^[A-Za-z0-9._-]{1,10}$/');
            // State and city are free text and optional: a city may be given without a state.
            $cityId = isset($item['city_id']) && (is_int($item['city_id']) || (is_string($item['city_id']) && ctype_digit($item['city_id']))) ? (int) $item['city_id'] : null;
            $country = self::clean($item['country'] ?? null, "region {$n} country", $problems, $countryCode === null);
            $state = self::clean($item['state'] ?? null, "region {$n} state/province", $problems, false);
            $city = self::clean($item['city'] ?? null, "region {$n} city", $problems, false);
            if ($country === null && $countryCode === null) {
                continue;
            }
            $resolved = $catalog->resolve([
                'country' => $country, 'state' => $state, 'city' => $city,
                'country_code' => $countryCode, 'state_code' => $stateCode, 'city_id' => $cityId,
            ]);
            if ($resolved['problems'] !== []) {
                foreach ($resolved['problems'] as $p) {
                    $problems[] = "region {$n}: {$p}";
                }

                continue;
            }
            $sel = $resolved['selection'];
            $country = (string) $sel['country'];
            $state = $sel['state'];
            $city = $sel['city'];
            $key = mb_strtolower("{$country}|{$state}|{$city}");
            if (isset($seen[$key])) {
                continue;   // the same place twice is one place
            }
            $seen[$key] = true;
            $out[] = ['country' => $country, 'state' => $state, 'city' => $city];
            $structured[] = $sel;
        }
        if ($problems !== []) {
            throw new RegionInvalid($problems);
        }

        return $out === [] ? null : new self($out, $structured);
    }

    /** @param list<string> $problems */
    private static function clean(mixed $v, string $what, array &$problems, bool $required): ?string
    {
        if ($v === null || (is_string($v) && trim($v) === '')) {
            if ($required) {
                $problems[] = "{$what}: required";
            }

            return null;
        }
        if (! is_string($v)) {
            $problems[] = "{$what}: must be text";

            return null;
        }
        $v = trim((string) preg_replace('/\s+/u', ' ', $v));
        if (mb_strlen($v) < 2 || mb_strlen($v) > self::MAX_NAME || preg_match('/^[\p{L}\p{M}0-9][\p{L}\p{M}0-9 .,\'’()\-]*$/u', $v) !== 1) {
            $problems[] = "{$what}: 2 to " . self::MAX_NAME . ' characters, letters, digits, spaces and . , \' ( ) - only';

            return null;
        }

        return $v;
    }

    // ── zones ────────────────────────────────────────────────────────────────

    /** A zone code as people write it ("North-East", "north east") in the one form the data uses (north_east), or null when it is not a zone. */
    public static function zoneCode(mixed $v): ?string
    {
        if (! is_string($v)) {
            return null;
        }
        $code = strtolower((string) preg_replace('/[\s-]+/', '_', trim($v)));

        return isset(GeoZones::ZONES[$code]) ? $code : null;
    }

    /**
     * The names of the states of a zone, A to Z (what a search is aimed at, what a source must name, what a signal's state is matched against). Empty when the geography
     * tables are not set up on this host: nothing is invented.
     *
     * @return list<string>
     */
    public static function zoneStates(string $zone): array
    {
        if (! GeoCatalog::ready()) {
            return [];
        }

        return array_values(array_map(fn (array $s) => (string) $s['name'], GeoCatalog::shared()->states('IN', $zone)));
    }

    /**
     * One zone place, checked: India only, no state or city beside it, a zone that exists, and the geography tables set up (a zone is read from them).
     *
     * @param  array<string, mixed>  $item
     * @param  list<string>  $problems
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}|null  [what is stored, the structured form], or null with a problem added
     */
    private static function zonePlace(array $item, int $n, array &$problems): ?array
    {
        $zone = self::zoneCode($item['zone']);
        if ($zone === null) {
            $problems[] = "region {$n} zone: choose one of " . implode(', ', array_keys(GeoZones::ZONES));

            return null;
        }
        foreach (['state', 'city', 'state_code', 'city_id'] as $key) {
            if (isset($item[$key]) && $item[$key] !== '') {
                $problems[] = "region {$n}: a zone stands for all of its states, so it takes no state or city (send either a zone, or a state and a city)";

                return null;
            }
        }
        $catalog = LocationCatalog::shared();
        foreach (['country_code', 'country'] as $key) {
            if (isset($item[$key]) && is_string($item[$key]) && trim($item[$key]) !== '' && ($catalog->country(trim($item[$key]))['code'] ?? null) !== 'IN') {
                $problems[] = "region {$n}: zones exist for India only";

                return null;
            }
        }
        if (! GeoCatalog::ready()) {
            $problems[] = "region {$n} zone: regions by zone are not set up on this server yet";

            return null;
        }
        $india = (string) ($catalog->country('IN')['name'] ?? 'India');

        return [
            ['country' => $india, 'state' => null, 'city' => null, 'zone' => $zone],
            ['country' => $india, 'state' => null, 'city' => null, 'country_code' => 'IN', 'state_code' => null, 'city_id' => null, 'verified' => true, 'source' => 'dataset', 'zone' => $zone],
        ];
    }

    // ── what was chosen ──────────────────────────────────────────────────────

    /** @return list<array<string, mixed>> {country, state, city}, and `zone` for a zone place */
    public function selections(): array
    {
        return $this->selections;
    }

    /**
     * The same places with the location catalogue's codes: country_code, state_code, city_id (null where the catalogue has none), verified, and source
     * (dataset | custom | legacy | unverified); and `zone` on a zone place. A place the catalogue
     * does not know is kept as typed with null codes: never converted to another country.
     *
     * @return list<array<string, mixed>>
     */
    public function structured(): array
    {
        return $this->structured !== [] ? $this->structured : array_map(fn ($s) => $s + ['country_code' => null, 'state_code' => null, 'city_id' => null, 'verified' => false, 'source' => 'unverified'], $this->selections);
    }

    /**
     * The one country every selected place is in (lower case), or null when the places span several countries (or none is named). This is what a
     * search provider's country bias should follow: biasing to one country when the person asked for another country's places finds nothing.
     */
    public function singleCountry(): ?string
    {
        $countries = array_values(array_unique(array_map(fn ($s) => mb_strtolower(trim((string) ($s['country'] ?? ''))), $this->selections())));
        $countries = array_values(array_filter($countries, fn ($c) => $c !== ''));

        return count($countries) === 1 ? $countries[0] : null;
    }

    /** "Surat, Gujarat, India; Kerala, India"; a zone is "North India (Chandigarh, Delhi, Haryana, ...)". */
    public function label(): string
    {
        return implode('; ', array_map(fn ($s) => isset($s['zone']) ? self::zoneLabel((string) $s['zone']) : implode(', ', array_filter([$s['city'], $s['state'], $s['country']])), $this->selections));
    }

    private static function zoneLabel(string $zone): string
    {
        $name = (GeoZones::ZONES[$zone][0] ?? $zone) . ' India';
        $states = self::zoneStates($zone);

        return $states === [] ? $name : $name . ' (' . implode(', ', $states) . ')';
    }

    /** The most specific place of each selection: the city, else the state/province, else the country; a zone is every state of the zone. @return list<string> */
    public function terms(): array
    {
        $terms = [];
        foreach ($this->selections as $s) {
            if (isset($s['zone'])) {
                // The zone's own state names are what a search can be aimed at and what a source can state; with them unknown the zone's name is all there is.
                array_push($terms, ...(self::zoneStates((string) $s['zone']) ?: [(GeoZones::ZONES[$s['zone']][0] ?? (string) $s['zone']) . ' India']));

                continue;
            }
            $terms[] = $s['city'] ?? $s['state'] ?? $s['country'];
        }

        return array_values(array_unique($terms));
    }

    /**
     * Does this request cover one of these places (a state / province, by name)? A state selection covers its own name; a city selection covers
     * its state; a zone covers each of its states. A country-only request covers none: it asks for the whole country, not for one state.
     *
     * @param  list<string>  $places
     */
    public function covers(array $places): bool
    {
        $wanted = array_map(fn ($p) => mb_strtolower(trim((string) $p)), $places);
        foreach ($this->selections as $s) {
            if (isset($s['zone'])) {
                foreach (self::zoneStates((string) $s['zone']) as $name) {
                    if (in_array(mb_strtolower($name), $wanted, true)) {
                        return true;
                    }
                }

                continue;
            }
            if ($s['state'] !== null && in_array(mb_strtolower($s['state']), $wanted, true)) {
                return true;
            }
        }

        return false;
    }

    /** @return 'zone'|'country'|'state'|'city' */
    private static function level(array $s): string
    {
        return isset($s['zone']) ? 'zone' : ($s['city'] !== null ? 'city' : ($s['state'] !== null ? 'state' : 'country'));
    }

    /**
     * A search query aimed at this scope: the ICP's own region words are taken out (they are somewhere else, or something wider) and the scope's
     * places are added. Never longer than a search provider accepts.
     *
     * @param  list<string>  $icpRegions  the ICP's saved regions (read only; never changed)
     */
    public function applyToQuery(string $q, array $icpRegions): string
    {
        foreach ($icpRegions as $r) {
            $r = trim((string) $r);
            if ($r !== '') {
                $q = (string) preg_replace('/(?<![\p{L}\p{N}])' . preg_quote($r, '/') . '(?![\p{L}\p{N}])/iu', ' ', $q);
            }
        }
        $q = (string) preg_replace(['/\(\s*(?:OR\s*)*\)/u', '/\(\s*OR\b/u', '/\bOR\s*\)/u', '/\bOR(?:\s+OR\b)+/u', '/^\s*OR\b/u', '/\bOR\s*$/u'], [' ', '(', ')', 'OR', ' ', ' '], $q);
        $q = trim((string) preg_replace('/\s+/u', ' ', $q));

        // A place the query already names is not added a second time.
        $terms = array_values(array_filter($this->terms(), fn ($t) => preg_match('/(?<![\p{L}\p{N}])' . preg_quote($t, '/') . '(?![\p{L}\p{N}])/iu', $q) !== 1));
        if ($terms === []) {
            return $q;
        }
        $quoted = array_map(fn ($t) => '"' . str_replace('"', '', $t) . '"', $terms);
        $where = count($quoted) === 1 ? $quoted[0] : '(' . implode(' OR ', $quoted) . ')';
        $max = 380 - mb_strlen($where) - 1;

        return trim(mb_substr($q, 0, max(20, $max)) . ' ' . $where);
    }

    /**
     * Does the SOURCE text itself name the requested place?
     *  - a city or state/province scope must be named in the source, or the candidate is outside the request;
     *  - a zone is any of its states: the source must name one of them, or the candidate is outside the request;
     *  - a country scope that the source does not name is "unconfirmed" (kept, and said so): many local pages never write the country's name,
     *    and that is not evidence the organisation is elsewhere.
     *
     * @param  string  $sourceText  the text the supporting quote was found in (already case-normalised is fine)
     * @return array{status: 'confirmed'|'unconfirmed'|'outside', matched: ?string, level: ?string, basis: string}
     */
    public function evidence(?string $candidateLocation, string $sourceText): array
    {
        $text = ' ' . StructuredAi::normalise($sourceText) . ' ';
        $countryOnly = false;
        $named = fn (string $term): bool => ($needle = StructuredAi::normalise($term)) !== '' && preg_match('/(?<![\p{L}\p{N}])' . preg_quote($needle, '/') . '(?![\p{L}\p{N}])/u', $text) === 1;
        foreach ($this->selections as $s) {
            if (isset($s['zone'])) {
                foreach (self::zoneStates((string) $s['zone']) as $state) {
                    if ($named($state)) {
                        return ['status' => 'confirmed', 'matched' => $state, 'level' => 'zone', 'basis' => 'source_text'];
                    }
                }

                continue;
            }
            $term = $s['city'] ?? $s['state'] ?? $s['country'];
            if ($named((string) $term)) {
                return ['status' => 'confirmed', 'matched' => $term, 'level' => self::level($s), 'basis' => 'source_text'];
            }
            $countryOnly = $countryOnly || self::level($s) === 'country';
        }

        return $countryOnly
            ? ['status' => 'unconfirmed', 'matched' => null, 'level' => 'country', 'basis' => 'not_stated_in_source']
            : ['status' => 'outside', 'matched' => null, 'level' => null, 'basis' => 'not_stated_in_source'];
    }
}
