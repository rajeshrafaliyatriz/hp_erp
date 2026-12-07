<?php

namespace App\Domain\Geo;

use App\Domain\Signals\Locations\LocationCatalog;
use Illuminate\Support\Facades\DB;

/**
 * Turns whatever a record says about where it is - a picked state id, a "Gujarat" in a state box, "Navrangpura, Ahmedabad - 380009" in a location box - into ids.
 * It is the ONE place that decides, so a lead, a signal and an organisation can never read the same text two ways.
 *
 * Rules (each pinned by tests with a mutation proof):
 *   1. Ids that are passed win and are checked (a city must belong to its state); the source is `selected` unless the caller says otherwise.
 *   2. Otherwise the text is matched by name, then by alias (Orissa > Odisha), then - for the state only - by its two-letter code from a state box.
 *   3. A city is looked up INSIDE the matched state. With no state, a city resolves only when exactly one state has a city of that name (Aurangabad is in Bihar and
 *      Maharashtra: no guess). Two different cities named in one text: no guess.
 *   4. A six-digit PIN is taken out of the text and kept as the postal code; it never decides a state by itself.
 *   5. Nothing is invented: a place the tables do not know stays empty (the caller keeps the words). A default country is applied only when the caller asks for it.
 *   6. Never overwrites: the resolver returns a place; GeoWriter decides what may be written and only fills gaps.
 */
final class GeoResolver
{
    private const POSTAL = '/(?<!\d)[1-9]\d{5}(?!\d)/';

    /** @var array<string, array{byKey: array<string, object>, byCode: array<string, object>, alias: array<string, int>, byId: array<int, object>}> */
    private array $stateIndex = [];

    /** @var array<string, list<object>> */
    private array $cityCache = [];

    public function __construct(private readonly GeoCatalog $catalog, private readonly ?LocationCatalog $countries = null)
    {
    }

    /**
     * @param  array<string, mixed>  $hints  country (name or code), state, city, location, postal, state_id, city_id, source
     * @param  string|null  $defaultCountry  ISO code to report when the text names no country and no state or city was found (the signals flow passes IN); null = never
     */
    public function resolve(array $hints, ?string $defaultCountry = null): GeoPlace
    {
        if (! GeoCatalog::ready()) {
            return GeoPlace::none();
        }
        $text = fn (string $k): string => isset($hints[$k]) && is_scalar($hints[$k]) ? trim((string) $hints[$k]) : '';
        $stateText = $text('state');
        $cityText = $text('city');
        $location = $text('location');
        $postal = $this->postalOf([$text('postal'), $location, $stateText, $cityText]);
        $given = isset($hints['source']) && in_array($hints['source'], GeoPlace::SOURCES, true) ? (string) $hints['source'] : null;

        // 1. ids that were passed
        $stateId = $this->intOf($hints['state_id'] ?? null);
        $cityId = $this->intOf($hints['city_id'] ?? null);
        if ($stateId !== null || $cityId !== null) {
            $placed = $this->fromIds($stateId, $cityId, $postal, $given ?? 'selected');
            if ($placed !== null) {
                return $placed;
            }
        }

        // 2. the country: the country box, else a country named among the location words ("Salem, Oregon, USA"); India's own names are tried first so "Goa" is never a country
        $country = null;
        $countryText = $text('country');
        $names = $this->countries ?? LocationCatalog::shared();
        if ($countryText !== '') {
            $country = $names->country($countryText)['code'] ?? null;
        }
        $statedCountry = $country !== null;
        $assumed = $country ?? 'IN';   // text with no country is read against India's tables: that is where the data is loaded
        $index = $this->index($assumed);
        if ($country === null && $location !== '') {
            foreach ($this->tokens($location) as $token) {
                $key = GeoKey::of($token);
                $named = $key === '' || $this->stateByKey($index, $key)[0] !== null || $this->citiesByKey('IN', $key, null) !== [] ? null : ($names->country($token)['code'] ?? null);
                if ($named !== null && $named !== 'IN') {
                    $country = $assumed = $named;
                    $statedCountry = true;
                    $index = $this->index($assumed);
                    break;
                }
                if ($named === 'IN') {
                    $statedCountry = true;
                }
            }
        }
        // a lone city name ("Salem", "Aurangabad") is only read against a country the caller or the text named; otherwise it could be anywhere in the world
        $cityAloneOk = $statedCountry || $defaultCountry !== null;

        // 3. the state: the state box first (a two-letter code is allowed there), then the location words
        $state = null;
        $alias = false;
        foreach ($this->tokens($stateText) as $token) {
            $key = GeoKey::of($token);
            [$hit, $viaAlias] = $key === '' ? [null, false] : $this->stateByKey($index, $key);
            if ($hit === null && preg_match('/^[A-Za-z]{2}$/', $token) === 1) {
                $hit = $index['byCode'][strtoupper($token)] ?? null;
            }
            if ($hit !== null) {
                [$state, $alias] = [$hit, $viaAlias];
                break;
            }
        }
        if ($state === null) {
            foreach ($this->tokens($location) as $token) {
                $key = GeoKey::of($token);
                [$hit, $viaAlias] = $key === '' ? [null, false] : $this->stateByKey($index, $key);
                if ($hit !== null) {
                    [$state, $alias] = [$hit, $viaAlias];
                    break;
                }
            }
        }
        if ($state === null && $location !== '') {
            $state = $this->stateInWords($index, $location);   // "Sector 62 Noida Uttar Pradesh": a state name inside the words, only when exactly one is there
        }

        // 4. the city: the city box, then the location words - inside the state when there is one
        $city = null;
        $found = [];
        if ($state !== null || $cityAloneOk) {
            foreach ([...$this->tokens($cityText), ...$this->tokens($location)] as $token) {
                $key = GeoKey::of($token);
                if ($key === '') {
                    continue;
                }
                foreach ($this->citiesByKey($assumed, $key, $state?->id) as $row) {
                    $found[$row->id] = $row;
                }
            }
        }
        if (count($found) === 1) {
            $city = reset($found);   // two different cities (or one name in two states) are never guessed between
            $state ??= $index['byId'][(int) $city->state_id] ?? $this->catalog->state((int) $city->state_id);
        }

        if ($state === null && $city === null) {
            return new GeoPlace($statedCountry ? $assumed : $defaultCountry, null, null, null, null, $postal, $given);
        }
        $source = $given ?? ($alias || ($city !== null && ! empty($city->via_alias)) ? 'alias' : 'text');

        return new GeoPlace((string) $state->country_code, (int) $state->id, $city ? (int) $city->id : null, (string) $state->name, $city ? (string) $city->name : null, $postal, $source);
    }

    /** A place built from the ids of an existing record (a lead's, a signal's): names looked up, nothing guessed. */
    public function fromIds(?int $stateId, ?int $cityId, ?string $postal = null, string $source = 'selected'): ?GeoPlace
    {
        $city = $cityId !== null ? $this->catalog->city($cityId) : null;
        if ($cityId !== null && $city === null) {
            return null;
        }
        if ($city !== null && $stateId !== null && (int) $city->state_id !== $stateId) {
            return null;   // a city that does not belong to the state it was sent with
        }
        $state = $this->catalog->state($stateId ?? (int) $city->state_id);
        if ($state === null) {
            return null;
        }

        return new GeoPlace((string) $state->country_code, (int) $state->id, $city ? (int) $city->id : null, (string) $state->name, $city ? (string) $city->name : null, $postal, $source);
    }

    // ── matching ─────────────────────────────────────────────────────────────

    /** @return array{0: object|null, 1: bool} [state, matched through an alias] */
    private function stateByKey(array $index, string $key): array
    {
        if (isset($index['byKey'][$key])) {
            return [$index['byKey'][$key], false];
        }
        if (isset($index['alias'][$key])) {
            return [$index['byId'][$index['alias'][$key]] ?? null, true];
        }

        return [null, false];
    }

    /** One state named inside free words ("Noida Uttar Pradesh"); two different states: none. */
    private function stateInWords(array $index, string $words): ?object
    {
        $padded = ' ' . GeoKey::of($words) . ' ';
        $hits = [];
        foreach ($index['byKey'] as $key => $row) {
            if (strlen($key) >= 4 && str_contains($padded, ' ' . $key . ' ')) {
                $hits[$row->id] = $row;
            }
        }
        foreach ($index['alias'] as $key => $id) {
            if (strlen($key) >= 4 && str_contains($padded, ' ' . $key . ' ') && isset($index['byId'][$id])) {
                $hits[$id] = $index['byId'][$id];
            }
        }

        return count($hits) === 1 ? reset($hits) : null;
    }

    /**
     * Cities of this name: inside the state when it is known, else in the whole country; a city alias (Bangalore) points at its real row. Always de-duplicated by id.
     *
     * @return list<object>
     */
    private function citiesByKey(string $country, string $key, ?int $stateId): array
    {
        $cacheKey = $country . '|' . $key . '|' . ($stateId ?? '*');
        if (isset($this->cityCache[$cacheKey])) {
            return $this->cityCache[$cacheKey];
        }
        $q = DB::table('geo_cities')->where('country_code', $country)->where('name_key', $key)->whereNull('retired_at');
        if ($stateId !== null) {
            $q->where('state_id', $stateId);
        }
        $rows = $q->get()->all();
        $aliasTarget = DB::table('geo_aliases')->where('country_code', $country)->where('kind', 'city')->where('alias_key', $key)->value('target_id');
        if ($aliasTarget !== null) {
            $city = $this->catalog->city((int) $aliasTarget);
            if ($city !== null && ($stateId === null || (int) $city->state_id === $stateId)) {
                $found = clone $city;
                $found->via_alias = true;   // reached through another spelling (Bangalore): the place's source says so
                $rows[] = $found;
            }
        }
        $byId = [];
        foreach ($rows as $row) {
            $byId[(int) $row->id] = $row;
        }

        return $this->cityCache[$cacheKey] = array_values($byId);
    }

    /** @return array{byKey: array<string, object>, byCode: array<string, object>, alias: array<string, int>, byId: array<int, object>} */
    private function index(string $country): array
    {
        if (isset($this->stateIndex[$country])) {
            return $this->stateIndex[$country];
        }
        $byKey = [];
        $byCode = [];
        $byId = [];
        foreach (DB::table('geo_states')->where('country_code', $country)->whereNull('retired_at')->get() as $s) {
            $byKey[(string) $s->name_key] = $s;
            $byCode[(string) $s->code] = $s;
            $byId[(int) $s->id] = $s;
        }
        $alias = [];
        foreach (DB::table('geo_aliases')->where('country_code', $country)->where('kind', 'state')->get() as $a) {
            $alias[(string) $a->alias_key] = (int) $a->target_id;
        }

        return $this->stateIndex[$country] = ['byKey' => $byKey, 'byCode' => $byCode, 'alias' => $alias, 'byId' => $byId];
    }

    // ── small helpers ────────────────────────────────────────────────────────

    /**
     * The pieces of a text: split on commas, semicolons, bars, slashes, line breaks and a spaced dash; a six-digit PIN is cut out first.
     *
     * @return list<string>
     */
    private function tokens(string $text): array
    {
        if ($text === '') {
            return [];
        }
        $clean = (string) preg_replace(self::POSTAL, ' ', $text);
        $parts = preg_split('/[,;|\/\r\n]+|\s[-–—]\s|[–—]/u', $clean) ?: [];

        return array_values(array_filter(array_map('trim', $parts), fn ($p) => $p !== ''));
    }

    /** @param  list<string>  $texts */
    private function postalOf(array $texts): ?string
    {
        foreach ($texts as $t) {
            if ($t !== '' && preg_match(self::POSTAL, $t, $m) === 1) {
                return $m[0];
            }
        }

        return null;
    }

    private function intOf(mixed $v): ?int
    {
        return (is_int($v) && $v > 0) || (is_string($v) && ctype_digit($v) && (int) $v > 0) ? (int) $v : null;
    }
}
