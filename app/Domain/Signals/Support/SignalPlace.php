<?php

namespace App\Domain\Signals\Support;

use App\Domain\Geo\GeoCatalog;
use App\Domain\Geo\GeoKey;
use App\Domain\Geo\GeoPlace;
use App\Domain\Geo\GeoResolver;
use App\Domain\Geo\GeoWriter;

/**
 * Where the signals flow reads a place from, in ONE spot (Docs/agentic-crm/briefs/GEO-CONTRACT.md, parts 3 and 7). The importer, the buyer resolver, the CSV/API/AI importers, the
 * documents and the hand-typed signal all end up here, so a record can never be read two ways.
 *
 *   - A place comes ONLY from what the record itself says (its buyer's state, city, pincode, address, country, location). The scope a run was generated for is NEVER copied in:
 *     "Gujarat" chosen for a run does not make an unplaced signal a Gujarat signal. A source that never names a city gives a signal with no city; it shows under Not recorded.
 *   - The signals flow reads text against India's tables when no country is named (`signals.region.default` is India), so a signal that names no place at all still carries
 *     country_code IN: "India-wide". State and city are set only when the words name them. The CRM never gets this default; it passes null.
 *   - When the words came out of a source text or an AI extraction the place's source is `evidence`; a CSV / API cell is read as text (or alias). An id a producer sends is checked.
 *   - A host that has not run the database step (GeoCatalog::ready() false, or the entity has no id columns) gets an empty place and writes nothing: the flow behaves exactly as before.
 */
final class SignalPlace
{
    /** The country the signals flow assumes when the words name none. */
    public const DEFAULT_COUNTRY = 'IN';

    private static ?GeoResolver $resolver = null;

    private static ?GeoCatalog $resolverFor = null;

    /** One resolver per catalogue (it keeps its state and city look-ups): a new catalogue (a test, a refresh) gets a new resolver. */
    public static function resolver(): GeoResolver
    {
        $catalog = GeoCatalog::shared();
        if (self::$resolver === null || self::$resolverFor !== $catalog) {
            self::$resolver = new GeoResolver($catalog);
            self::$resolverFor = $catalog;
        }

        return self::$resolver;
    }

    /** Forget the resolver (tests that rebuild the geography). */
    public static function flush(): void
    {
        self::$resolver = null;
        self::$resolverFor = null;
    }

    /**
     * The place a buyer block names: `country`, `state`, `city`, `pincode` (or `postal_code`), `location`, and `place_source` ('evidence' when the words were read from a source text).
     * Ids the producer sent (`state_id`, `city_id`) are checked by the resolver. Nothing is invented: an empty place is returned for text that names none (still carrying India).
     *
     * @param  array<string, mixed>  $buyer
     */
    public static function ofBuyer(array $buyer): GeoPlace
    {
        if (! GeoCatalog::ready()) {
            return GeoPlace::none();
        }
        // "Identified from Source", "N/A" and the like are no place: they are dropped BEFORE the resolver sees them, so a placeholder can never be matched by luck, and the
        // record falls back to the India default exactly like a record with an empty box. A country alone ("India", "Singapore") is a country: it gives country_code only.
        $text = fn (string $k): ?string => PlacePlaceholders::clean($buyer[$k] ?? null);

        return self::resolver()->resolve(array_filter([
            'country' => $text('country'), 'state' => $text('state'), 'city' => $text('city'), 'location' => $text('location'),
            'postal' => $text('pincode') ?? $text('postal_code'),
            'state_id' => $buyer['state_id'] ?? null, 'city_id' => $buyer['city_id'] ?? null,
            'source' => $text('place_source'),
        ], fn ($v) => $v !== null), self::DEFAULT_COUNTRY);
    }

    /**
     * The place a signal is stored with: its own, else (when the record names no state or city) its company's, so a signal never has less than the company it is about. When neither
     * names one, the signal's own (India-wide) place stands. Reads the company's own ids; never a run's scope.
     *
     * @param  array<string, mixed>|object|null  $companyRow  the g2g_companies row (its attributes)
     */
    public static function forSignal(GeoPlace $own, array|object|null $companyRow): GeoPlace
    {
        if (! $own->isEmpty() || $companyRow === null || ! GeoWriter::ready('company')) {
            return $own;
        }
        $company = GeoWriter::placeOf('company', $companyRow);

        return $company->isEmpty() ? $own : $company;
    }

    /**
     * What to add to a company's row for the place this buyer block names (an INSERT, or the gaps of an UPDATE): the ids, country, the catalogue's words, the PIN and the address
     * line, only into columns that exist on this host and only where the row has nothing (GeoWriter fills gaps; nothing recorded is ever replaced). Empty on a host that has not run
     * the database step, so the company is written exactly as before.
     *
     * One more guard, because wrong is worse than missing: a company that already says its place in WORDS (its `state` text) but has no ids yet (a row from before the ids existed)
     * is not given ids from a record that names a DIFFERENT state: the two disagree, and which one is right is not for this step to guess. The geo:backfill reads the words.
     *
     * @param  array<string, mixed>  $buyer
     * @param  array<string, mixed>|object|null  $current  the company's row so far (null = a new company)
     * @return array<string, mixed>
     */
    public static function companyAttributes(array $buyer, array|object|null $current = null): array
    {
        if (! GeoWriter::ready('company')) {
            return [];
        }
        $cols = GeoWriter::columns('company');
        $cur = $current === null ? [] : (array) $current;
        $place = self::ofBuyer($buyer);
        $wordsState = trim((string) ($cur[$cols['text_state'] ?? 'state'] ?? ''));
        if (($cur[$cols['state']] ?? null) === null && $wordsState !== '' && $place->stateName !== null && GeoKey::of($wordsState) !== GeoKey::of($place->stateName)) {
            $place = new GeoPlace($place->countryCode, null, null, null, null, $place->postalCode, $place->source);
        }
        $attrs = GeoWriter::attributes('company', $place, $current);
        if (isset($cols['address']) && ($cur[$cols['address']] ?? '') === '' && ($address = self::address($buyer)) !== null) {
            $attrs[$cols['address']] = $address;
        }

        return $attrs;
    }

    /** The street / address text a source states, cut to the company's `address_line` width (255). Null when none. */
    public static function address(array $buyer): ?string
    {
        $a = PlacePlaceholders::clean($buyer['address'] ?? null);

        return $a === null ? null : mb_substr($a, 0, 255);
    }
}
