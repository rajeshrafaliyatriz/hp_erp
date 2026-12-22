<?php

namespace App\Domain\Geo;

use App\Domain\Signals\Locations\LocationCatalog;
use App\Support\ColumnExists;
use Illuminate\Support\Facades\DB;

/**
 * Writes a GeoPlace into a record's columns - and only where that is safe.
 *
 *   - Only columns that EXIST are written (the code deploys before the database step; a host without the columns behaves exactly as before).
 *   - Gaps only: a column that already holds a value is never overwritten, so a place a person picked is never replaced by a guess.
 *   - The words (state / city / country text columns) are filled from the catalogue names when they are empty, cut to the column's width in code (live is not strict).
 *   - A place with no state and no city writes nothing but the country code and postal code it carries.
 *
 * attributes() builds the extra attributes for an INSERT or UPDATE the caller is already making; fillRow() updates a row that exists.
 * placeOf() reads a record's own columns back into a GeoPlace, so a conversion copies from the row it is converting.
 */
final class GeoWriter
{
    /** Which columns exist, kept PER APPLICATION (a test starts a new application and a new database). @var \WeakMap<object, array<string, array<string, string>>>|null */
    private static ?\WeakMap $bags = null;

    /** @return array<string, string> role => column, only for columns that exist on this host: country, state, city, source, postal, address + the text roles */
    public static function columns(string $entity): array
    {
        self::$bags ??= new \WeakMap();
        $app = app();
        $known = self::$bags[$app] ?? [];
        if (isset($known[$entity])) {
            return $known[$entity];
        }
        $def = GeoSchema::of($entity);
        $have = array_flip(ColumnExists::all((string) $def['table']));
        $roles = ['country' => $def['country'], 'state' => $def['state'], 'city' => $def['city'], 'source' => $def['source'],
            'postal' => $def['extra']['postal_code'] ?? null ? 'postal_code' : null, 'address' => isset($def['extra']['address_line']) ? 'address_line' : null,
            'text_country' => $def['text_country'] ?? null, 'text_state' => $def['text_state'] ?? null, 'text_city' => $def['text_city'] ?? null, 'text_postal' => $def['text_postal'] ?? null];
        $out = [];
        foreach ($roles as $role => $column) {
            if ($column !== null && isset($have[$column])) {
                $out[$role] = (string) $column;
            }
        }

        $known[$entity] = $out;
        self::$bags[$app] = $known;

        return $out;
    }

    /** True when this host has the id columns (the database step has run for this table). */
    public static function ready(string $entity): bool
    {
        $c = self::columns($entity);

        return isset($c['state'], $c['city']);
    }

    /** Forget which columns exist (tests that build tables, a command that just migrated). */
    public static function flush(): void
    {
        self::$bags ??= new \WeakMap();
        unset(self::$bags[app()]);
    }

    /**
     * The attributes to add to a payload.
     *
     * @param  array<string, mixed>|object|null  $current  what the record already holds (for an update): a non-empty value is left alone. null = a new record
     * @return array<string, mixed>
     */
    public static function attributes(string $entity, GeoPlace $place, array|object|null $current = null): array
    {
        $cols = self::columns($entity);
        $cur = $current === null ? [] : (array) $current;
        $empty = fn (string $col): bool => ! array_key_exists($col, $cur) || $cur[$col] === null || $cur[$col] === '';
        $width = (int) (GeoSchema::of($entity)['width'] ?? 191);
        $out = [];
        $put = function (string $role, mixed $value) use ($cols, $empty, &$out): void {
            if ($value !== null && $value !== '' && isset($cols[$role]) && $empty($cols[$role])) {
                $out[$cols[$role]] = $value;
            }
        };

        $put('country', $place->countryCode);
        $put('postal', $place->postalCode);
        $put('text_postal', $place->postalCode);
        if ($place->isEmpty()) {
            return $out;
        }
        // The ids are written as a pair: a state id is never left beside an older city id of another state.
        if (isset($cols['state']) && $empty($cols['state']) && (! isset($cols['city']) || $empty($cols['city']))) {
            $put('state', $place->stateId);
            $put('city', $place->cityId);
            $put('source', $place->source);
        } elseif (isset($cols['state']) && ! $empty($cols['state']) && $place->stateId === (int) $cur[$cols['state']] && isset($cols['city']) && $empty($cols['city'])) {
            $put('city', $place->cityId);   // same state already recorded: the city may be added
        }
        $put('text_state', self::cut($place->stateName, $width));
        $put('text_city', self::cut($place->cityName, $width));
        if (isset($cols['text_country']) && $place->countryCode !== null) {
            $put('text_country', self::cut(self::countryName($place->countryCode), $width));
        }

        return $out;
    }

    /**
     * A person's own choice (a picker, an edit form): ALL the columns are set to this place, replacing what was there - including clearing them when the place is empty - and the
     * words follow the ids. The one place where writing over a value is right; every automatic flow uses attributes() and fills gaps only.
     *
     * @return array<string, mixed>
     */
    public static function explicit(string $entity, GeoPlace $place): array
    {
        $cols = self::columns($entity);
        $width = (int) (GeoSchema::of($entity)['width'] ?? 191);
        $out = [];
        $set = function (string $role, mixed $value) use ($cols, &$out): void {
            if (isset($cols[$role])) {
                $out[$cols[$role]] = $value === '' ? null : $value;
            }
        };
        $set('country', $place->countryCode);
        $set('state', $place->stateId);
        $set('city', $place->cityId);
        $set('source', $place->isEmpty() ? null : ($place->source ?? 'selected'));
        $set('text_state', self::cut($place->stateName, $width));
        $set('text_city', self::cut($place->cityName, $width));
        if (isset($cols['text_country'])) {
            $set('text_country', $place->countryCode !== null ? self::cut(self::countryName($place->countryCode), $width) : null);
        }
        if ($place->postalCode !== null) {
            $set('postal', $place->postalCode);
            $set('text_postal', $place->postalCode);
        }

        return $out;
    }

    /**
     * Fill the gaps of a row that exists. Returns the attributes written (empty = nothing changed).
     *
     * @return array<string, mixed>
     */
    public static function fillRow(string $entity, int|string $id, GeoPlace $place, string $keyColumn = 'id'): array
    {
        $table = GeoSchema::table($entity);
        $row = DB::table($table)->where($keyColumn, $id)->first();
        if ($row === null) {
            return [];
        }
        $attrs = self::attributes($entity, $place, $row);
        if ($attrs !== []) {
            DB::table($table)->where($keyColumn, $id)->update($attrs);
        }

        return $attrs;
    }

    /** A record's own place columns read back as a GeoPlace (names looked up), or an empty place when they are empty or this host has no columns. */
    public static function placeOf(string $entity, array|object $row): GeoPlace
    {
        $cols = self::columns($entity);
        $r = (array) $row;
        $stateId = isset($cols['state'], $r[$cols['state']]) && $r[$cols['state']] !== null ? (int) $r[$cols['state']] : null;
        $cityId = isset($cols['city'], $r[$cols['city']]) && $r[$cols['city']] !== null ? (int) $r[$cols['city']] : null;
        $country = isset($cols['country'], $r[$cols['country']]) && $r[$cols['country']] !== null ? (string) $r[$cols['country']] : null;
        $postal = isset($cols['postal'], $r[$cols['postal']]) && $r[$cols['postal']] !== null ? (string) $r[$cols['postal']] : (isset($cols['text_postal'], $r[$cols['text_postal']]) && $r[$cols['text_postal']] !== null && $r[$cols['text_postal']] !== '' ? (string) $r[$cols['text_postal']] : null);
        $source = isset($cols['source'], $r[$cols['source']]) && $r[$cols['source']] !== null ? (string) $r[$cols['source']] : null;
        if ($stateId === null && $cityId === null) {
            return new GeoPlace($country, null, null, null, null, $postal, $source);
        }
        $catalog = GeoCatalog::shared();
        $city = $cityId !== null ? $catalog->city($cityId) : null;
        $state = $catalog->state($stateId ?? (int) ($city->state_id ?? 0));

        return new GeoPlace($country ?? ($state->country_code ?? null), $state ? (int) $state->id : $stateId, $cityId, $state->name ?? null, $city->name ?? null, $postal, $source);
    }

    /** The country's name in words (India), for the text column. */
    public static function countryName(string $code): ?string
    {
        return LocationCatalog::shared()->country($code)['name'] ?? null;
    }

    private static function cut(?string $value, int $width): ?string
    {
        return $value === null ? null : mb_substr($value, 0, $width);
    }
}
