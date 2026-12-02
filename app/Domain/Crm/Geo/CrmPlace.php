<?php

namespace App\Domain\Crm\Geo;

use App\Domain\Geo\GeoCatalog;
use App\Domain\Geo\GeoFacets;
use App\Domain\Geo\GeoFilter;
use App\Domain\Geo\GeoPlace;
use App\Domain\Geo\GeoResolver;
use App\Domain\Geo\GeoSchema;
use App\Domain\Geo\GeoWriter;
use App\Domain\Signals\Support\PlacePlaceholders;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * The CRM's side of Region > State > City (Docs/agentic-crm/briefs/GEO-CONTRACT.md, sections 2 and 3): ONE place that the four CRM controllers (leads, organisations, contacts,
 * opportunities), the conversions and the bridges ask, so a place is read, written, copied and filtered the same way everywhere and the rules below cannot drift between
 * seven copies. The reference data, the resolver, the writer and the filter are the spine (App\Domain\Geo); this class only decides WHEN to use them in the CRM.
 *
 * Writing a record (forWrite), in this order:
 *   1. the request carries ids (stateId / cityId, the picker's pick)  -> the ids are checked (a city must belong to its state; an unknown id is a refusal, never ignored),
 *      the place replaces whatever the record had and its words follow the catalogue names (GeoWriter::explicit);
 *   2. no ids, but the place WORDS changed in this request                -> the words are resolved; the ids follow them, and a text that resolves to nothing CLEARS the ids so they
 *      never point at an old place. The words stay exactly as the person typed them (a "Navrangpura, Ahmedabad" is not shortened to "Ahmedabad");
 *   3. nothing about the place was sent (or the words were sent unchanged, as a whole form does)  -> the record's place is left alone.
 * A create with only words resolves them and writes the ids as well (gaps only: GeoWriter::attributes). An empty id (a form's blank pick) counts as "not sent", so an ordinary edit
 * of a phone number never wipes a place.
 *
 * Copying a place at a conversion (copy / copyPlace): the ids are read from the row being converted (GeoWriter::placeOf) and written to the new record (GeoWriter::attributes),
 * gaps only, so the ids are the SAME at every step of lead > opportunity > organisation > contact. Nothing is guessed: a row without ids copies none.
 *
 * Every function is a no-op on a host that has not run the database step (the code deploys first): GeoCatalog::ready() / GeoWriter::ready() say no and the CRM behaves as before.
 */
final class CrmPlace
{
    /**
     * Where each entity's place arrives in a request: the ids (camelCase as the CRM spells it, then the column name) and the words (the keys of the entity's own text columns).
     *
     * @var array<string, array{state: list<string>, city: list<string>, text: array<string, list<string>>}>
     */
    private const FORM = [
        'lead' => ['state' => ['stateId', 'state_id'], 'city' => ['cityId', 'city_id'],
            'text' => ['country' => ['country'], 'state' => ['state'], 'city' => ['city'], 'postal' => ['postalCode']]],
        'organization' => ['state' => ['billingStateId', 'billing_state_id'], 'city' => ['billingCityId', 'billing_city_id'],
            'text' => ['country' => ['billingCountry'], 'state' => ['billingState'], 'city' => ['billingCity'], 'postal' => ['billingCode']]],
        'contact' => ['state' => ['mailingStateId', 'mailing_state_id'], 'city' => ['mailingCityId', 'mailing_city_id'],
            'text' => ['country' => ['mailingCountry'], 'state' => ['mailingState'], 'city' => ['mailingCity'], 'postal' => ['mailingCode', 'mailingPostalCode']]],
        'opportunity' => ['state' => ['stateId', 'state_id'], 'city' => ['cityId', 'city_id'], 'text' => []],
    ];

    // ── reading ──────────────────────────────────────────────────────────────

    /** @return array<string, int|null> the two ids a resource shows, under the keys of the entity (stateId / cityId, billingStateId / ..., mailingStateId / ...); null where nothing is recorded */
    public static function ids(string $entity, object $row): array
    {
        $def = GeoSchema::of($entity);
        $keys = self::FORM[$entity];
        $state = $row->{$def['state']} ?? null;
        $city = $row->{$def['city']} ?? null;

        return [$keys['state'][0] => $state ? (int) $state : null, $keys['city'][0] => $city ? (int) $city : null];
    }

    // ── writing a record from a request ──────────────────────────────────────

    /** @return array<string, string> the validation rules of the place fields of this entity (ids; and the widths of the words where the table is narrow: organisations 50 / 30) */
    public static function rules(string $entity): array
    {
        $form = self::FORM[$entity];
        $rules = [$form['state'][0] => 'nullable|integer|min:1', $form['city'][0] => 'nullable|integer|min:1'];
        if ($entity === 'organization') {
            // crm_organizations keeps city, state and country in 50 characters and the postal code in 30; the live database cuts silently, so a longer value is refused here.
            $rules += ['billingCity' => 'nullable|string|max:50', 'billingState' => 'nullable|string|max:50', 'billingCountry' => 'nullable|string|max:50', 'billingCode' => 'nullable|string|max:30'];
        }

        return $rules;
    }

    /** A blank id (what an empty form field or CSV cell sends) becomes null, so `nullable|integer` treats it as "left blank" (the same as store() does for assignedTo). */
    public static function normalise(Request $request, string $entity): void
    {
        foreach ([...self::FORM[$entity]['state'], ...self::FORM[$entity]['city']] as $key) {
            if ($request->has($key) && $request->input($key) === '') {
                $request->merge([$key => null]);
            }
        }
    }

    /**
     * What to add to a create / update payload for the place the request carries.
     *
     * @param  array<string, mixed>  $input  the request's input
     * @param  array<string, mixed>  $payload  the column => value payload the controller built (a create: every mapped column; an update: only the columns that were sent)
     * @param  object|null  $existing  the stored row of an update (its words decide whether the words "changed"); null for a create
     * @return array{attributes: array<string, mixed>, problem: array{field: string, message: string}|null}
     */
    public static function forWrite(string $entity, array $input, array $payload, ?object $existing = null): array
    {
        $nothing = ['attributes' => [], 'problem' => null];
        if (! GeoCatalog::ready() || ! GeoWriter::ready($entity)) {
            return $nothing;   // this host has not run the database step: ids are ignored and the words are stored as they always were
        }
        $form = self::FORM[$entity];
        $resolver = new GeoResolver(GeoCatalog::shared());

        // 1. the person picked a place: ids win, are checked, and replace
        $stateId = self::idIn($input, $form['state']);
        $cityId = self::idIn($input, $form['city']);
        if ($stateId !== null || $cityId !== null) {
            $place = $resolver->fromIds($stateId, $cityId, null, 'selected');
            if ($place === null) {
                return ['attributes' => [], 'problem' => ['field' => $form['state'][0], 'message' => 'Choose a state and a city from the list (the city must belong to the state).']];
            }

            return ['attributes' => GeoWriter::explicit($entity, $place), 'problem' => null];
        }

        // 2. no ids: have the words changed (or, on a create, been given)?
        $def = GeoSchema::of($entity);
        $sent = [];
        foreach ($form['text'] as $role => $keys) {
            foreach ($keys as $key) {
                if (array_key_exists($key, $input)) {
                    $sent[$role] = is_scalar($input[$key]) ? trim((string) $input[$key]) : '';
                    break;
                }
            }
        }
        // Only the words that SAY where it is count as a change: country, state, city. A postal code edited on its own never touches the ids (a PIN decides no state by itself).
        $changed = false;
        foreach (array_intersect_key($sent, ['country' => 1, 'state' => 1, 'city' => 1]) as $role => $value) {
            $column = $def['text_' . $role] ?? null;
            if ($column !== null && $value !== ($existing === null ? '' : trim((string) ($existing->{$column} ?? '')))) {
                $changed = true;
                break;
            }
        }
        if (! $changed) {
            return $nothing;   // 3. nothing about the place was said: leave it alone
        }

        $words = [];
        foreach (['country', 'state', 'city', 'postal'] as $role) {
            $column = $def['text_' . $role] ?? null;
            // "N/A", "Unknown", "Identified from Source" are no place (PlacePlaceholders, the one list the signals flow uses too): they are never read as one. The stored words are untouched.
            $words[$role] = PlacePlaceholders::clean($sent[$role] ?? ($existing !== null && $column !== null ? trim((string) ($existing->{$column} ?? '')) : '')) ?? '';
        }
        // Resolved against what the words say and nothing more: a country alone ("India", "Nepal") gives a country and no state or city; text the tables do not know, or that two places
        // share (Aurangabad), resolves to nothing - wrong is worse than missing.
        $place = $resolver->resolve($words);

        if ($existing === null) {
            return ['attributes' => GeoWriter::attributes($entity, $place, $payload), 'problem' => null];   // a new record: gaps only, the typed words stay
        }

        // An edit: the ids are replaced by what the new words resolve to (nothing, when they resolve to nothing), but the words stay exactly as they were typed or stored.
        $attributes = GeoWriter::explicit($entity, $place);
        foreach (['text_country', 'text_state', 'text_city', 'text_postal'] as $role) {
            if (isset(GeoWriter::columns($entity)[$role])) {
                unset($attributes[GeoWriter::columns($entity)[$role]]);
            }
        }

        return ['attributes' => $attributes, 'problem' => null];
    }

    /** The 422 body of a refused place. @param  array{field: string, message: string}  $problem @return array<string, mixed> */
    public static function problemBody(array $problem): array
    {
        return ['status' => 0, 'message' => $problem['message'], 'errors' => [$problem['field'] => [$problem['message']]]];
    }

    // ── copying a place from one record to the next ──────────────────────────

    /**
     * The place of a row of $from, written onto a new record of $to: ids and words, gaps only. Empty on a host that lacks $to's id columns (the CRM then converts exactly as before)
     * and for a row that has no ids.
     *
     * @param  array<string, mixed>|object  $row  the row being converted
     * @param  array<string, mixed>|object|null  $current  what the new record already holds (a non-empty value is never overwritten)
     * @return array<string, mixed>
     */
    public static function copy(string $from, array|object $row, string $to, array|object|null $current = null): array
    {
        if (! GeoCatalog::ready() || ! GeoWriter::ready($to)) {
            return [];
        }

        return GeoWriter::attributes($to, GeoWriter::placeOf($from, $row), $current);
    }

    /**
     * The first place of these rows that has a state or a city: the most specific record first (a person, then their company, then the signal). Each is [entity, row].
     *
     * @param  list<array{0: string, 1: array<string, mixed>|object|null}>  $candidates
     */
    public static function firstOf(array $candidates): GeoPlace
    {
        if (! GeoCatalog::ready()) {
            return GeoPlace::none();
        }
        foreach ($candidates as [$entity, $row]) {
            if ($row === null || ! GeoWriter::ready($entity)) {
                continue;
            }
            $place = GeoWriter::placeOf($entity, $row);
            if (! $place->isEmpty()) {
                return $place;
            }
        }

        return GeoPlace::none();
    }

    /** A place written onto a new record of $to (the same as copy(), for a place already in hand). @return array<string, mixed> */
    public static function copyPlace(GeoPlace $place, string $to, array|object|null $current = null): array
    {
        if (! GeoCatalog::ready() || ! GeoWriter::ready($to)) {
            return [];
        }

        return GeoWriter::attributes($to, $place, $current);
    }

    /** A live organisation's place (its billing place), read in this organisation's own rows only; empty when it has none. */
    public static function ofOrganization(int $tenant, ?int $organizationId): GeoPlace
    {
        if ($organizationId === null || ! GeoCatalog::ready() || ! GeoWriter::ready('organization')) {
            return GeoPlace::none();
        }
        $row = DB::table('crm_organizations')->where('sub_institute_id', $tenant)->where('id', $organizationId)->whereNull('deleted_at')->first();

        return $row === null ? GeoPlace::none() : GeoWriter::placeOf('organization', $row);
    }

    /** Does this organisation row say anything about where it is (ids, or the words of its billing state / city)? */
    public static function organizationHasPlace(object $row): bool
    {
        return self::hasPlace('organization', $row);
    }

    /** Does this row say anything about where it is: a state or city id, or the words of its state or city? (A country alone is not a place.) */
    public static function hasPlace(string $entity, object $row): bool
    {
        $def = GeoSchema::of($entity);
        foreach (['state', 'city', 'text_state', 'text_city'] as $key) {
            $value = $row->{$def[$key] ?? ''} ?? null;
            if ($value !== null && trim((string) $value) !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * What a merge may copy from a duplicate into the survivor's blank fields, with the place handled as ONE unit. The generic merge fills blank columns one by one, which would put a city id
     * of one record beside a state id of another (Pune beside Gujarat) - a place that does not exist is worse than none. So the place columns (the two ids, the country code and the source)
     * are taken out of the field-by-field fill and are copied together, from the duplicate, only into a survivor that says nothing about where it is (no ids and no words), and only
     * into the columns that are blank. A survivor that has a place keeps exactly its own. The words keep the generic rule.
     *
     * @param  array<string, mixed>  $fill  column => value the generic merge is about to write
     * @return array<string, mixed>
     */
    public static function mergeFill(string $table, object $survivor, object $duplicate, array $fill): array
    {
        $entity = GeoSchema::entityOfTable($table);
        if (! in_array($entity, ['lead', 'organization', 'contact'], true) || ! GeoCatalog::ready() || ! GeoWriter::ready($entity)) {
            return $fill;
        }
        $def = GeoSchema::of($entity);
        $unit = array_values(array_filter([$def['country'], $def['state'], $def['city'], $def['source']]));
        $fill = array_diff_key($fill, array_flip($unit));
        if (self::hasPlace($entity, $survivor)) {
            return $fill;
        }
        foreach ($unit as $column) {
            $mine = $survivor->{$column} ?? null;
            $theirs = $duplicate->{$column} ?? null;
            if (($mine === null || $mine === '') && $theirs !== null && $theirs !== '') {
                $fill[$column] = $theirs;
            }
        }

        return $fill;
    }

    /**
     * An existing organisation found by its exact name gets the place it lacks and nothing else: only when it records NO place at all (no ids and no words), and only the gaps
     * (GeoWriter::fillRow). A place a person typed or picked is never overwritten, and an organisation whose words disagree with the incoming ids is left to the backfill.
     *
     * @return array<string, mixed> what was written (empty = nothing changed)
     */
    public static function fillOrganization(object $existing, GeoPlace $place): array
    {
        if ($place->isEmpty() || ! GeoCatalog::ready() || ! GeoWriter::ready('organization') || self::organizationHasPlace($existing)) {
            return [];
        }

        return GeoWriter::fillRow('organization', (int) $existing->id, $place);
    }

    /**
     * Columns to select when a place is read from a row of $entity whose query names its columns (only the ones this host has).
     *
     * @return list<string>
     */
    public static function columns(string $entity): array
    {
        return GeoCatalog::ready() && GeoWriter::ready($entity) ? array_values(GeoWriter::columns($entity)) : [];
    }

    // ── lists ────────────────────────────────────────────────────────────────

    /** Narrow a list query to the zone / state / city of the request. A host that cannot filter (no tables, no columns) ignores the parameters. */
    public static function filter(GeoFilter $geo, string $entity, Builder $query, string $stateColumn, string $cityColumn): void
    {
        if ($geo->isActive() && $geo->canApply($entity)) {
            $geo->apply($query, $stateColumn, $cityColumn);
        }
    }

    /**
     * The `geo_facets` answer of a list that was asked for it (`geo_facets=1`), computed over the rows that pass EVERY non-geo filter ($base carries them and no geo filter), or null when it
     * was not asked for (then the key is not sent at all, so a list's exact-key contract stays valid). `available: false` on a host that cannot filter.
     *
     * @return array<string, mixed>|null
     */
    public static function facets(Request $request, GeoFilter $geo, string $entity, Builder $base, string $stateColumn, string $cityColumn): ?array
    {
        if (! $request->boolean('geo_facets')) {
            return null;
        }

        return $geo->canApply($entity) ? GeoFacets::compute(GeoFilter::groups($base, $stateColumn, $cityColumn), $geo) : GeoFacets::unavailable();
    }

    // ── small helpers ────────────────────────────────────────────────────────

    /** The first non-empty positive id among these request keys, or null. @param  array<string, mixed>  $input @param  list<string>  $keys */
    private static function idIn(array $input, array $keys): ?int
    {
        foreach ($keys as $key) {
            $value = $input[$key] ?? null;
            if ((is_int($value) && $value > 0) || (is_string($value) && ctype_digit(trim($value)) && (int) trim($value) > 0)) {
                return (int) (is_string($value) ? trim($value) : $value);
            }
        }

        return null;
    }
}
