<?php

namespace App\Domain\Geo;

use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;

/**
 * The Region / State / City filter every list shares (Docs/agentic-crm/briefs/GEO-CONTRACT.md, part C).
 *
 *   ?zone=north,south      zone codes (geo_zones.code)       -> the states of those zones
 *   ?state=12,40           geo_states.id                     ?city=345  geo_cities.id
 *   any of them may include `none` = Not recorded (no state / no city on the record)
 *
 * Within one parameter the values are OR; the three parameters are ANDed (and ANDed with every other filter of the list). A zone and a state chosen together mean "this state, and it
 * must be in that zone". Unknown zone codes and non-numeric ids are dropped, not errors: a stale bookmark must not break a list.
 *
 * apply() is a plain WHERE on indexed id columns; matches() is the same rule for a list filtered in PHP (Outreach). Both are no-ops when the geography is not set up on this host
 * (isActive() is then false), so a request that carries the parameters before the database step is simply not filtered - and GeoFacets answers `available: false` so the screen hides the bar.
 */
final class GeoFilter
{
    /**
     * @param  list<string>  $zones
     * @param  list<int>  $states
     * @param  list<int>  $cities
     */
    public function __construct(
        public readonly array $zones = [],
        public readonly array $states = [],
        public readonly array $cities = [],
        public readonly bool $zoneNone = false,
        public readonly bool $stateNone = false,
        public readonly bool $cityNone = false,
    ) {
    }

    /** @param  Request|array<string, mixed>  $input */
    public static function fromInput(Request|array $input): self
    {
        $get = fn (string $k) => $input instanceof Request ? $input->query($k, $input->input($k)) : ($input[$k] ?? null);
        $list = function (mixed $v): array {
            if (is_array($v)) {
                $v = implode(',', array_map('strval', $v));
            }

            return is_string($v) || is_int($v) ? array_values(array_filter(array_map('trim', explode(',', (string) $v)), fn ($p) => $p !== '')) : [];
        };
        $zones = [];
        $zoneNone = false;
        foreach ($list($get('zone')) as $z) {
            if ($z === 'none') {
                $zoneNone = true;
            } elseif (isset(GeoZones::ZONES[$z])) {
                $zones[] = $z;
            }
        }
        [$states, $stateNone] = self::ids($list($get('state')));
        [$cities, $cityNone] = self::ids($list($get('city')));

        return new self(array_values(array_unique($zones)), $states, $cities, $zoneNone, $stateNone, $cityNone);
    }

    /** @param  list<string>  $parts  @return array{0: list<int>, 1: bool} */
    private static function ids(array $parts): array
    {
        $ids = [];
        $none = false;
        foreach ($parts as $p) {
            if ($p === 'none') {
                $none = true;
            } elseif (ctype_digit($p) && (int) $p > 0) {
                $ids[] = (int) $p;
            }
        }

        return [array_values(array_unique($ids)), $none];
    }

    /** Is any of the three levels chosen? (Says nothing about whether this host can filter: see canApply.) */
    public function isActive(): bool
    {
        return $this->zones !== [] || $this->states !== [] || $this->cities !== [] || $this->zoneNone || $this->stateNone || $this->cityNone;
    }

    public function hasZone(): bool
    {
        return $this->zones !== [] || $this->zoneNone;
    }

    public function hasState(): bool
    {
        return $this->states !== [] || $this->stateNone;
    }

    public function hasCity(): bool
    {
        return $this->cities !== [] || $this->cityNone;
    }

    /** The states the chosen zones stand for. @return list<int> */
    public function zoneStateIds(): array
    {
        return $this->zones === [] ? [] : GeoCatalog::shared()->stateIdsOfZones($this->zones);
    }

    /** Can this host filter at all (the tables and the columns of $entity are there)? */
    public function canApply(string $entity): bool
    {
        return GeoCatalog::ready() && GeoWriter::ready($entity);
    }

    /**
     * Narrow a query. $stateColumn / $cityColumn are the qualified id columns of the record's table ('o.billing_state_id').
     * Only the levels in $levels are applied (the facets count a level with its ancestors only).
     *
     * @param  list<string>  $levels  any of 'zone', 'state', 'city'
     */
    public function apply(Builder $query, string $stateColumn, ?string $cityColumn = null, array $levels = ['zone', 'state', 'city']): Builder
    {
        if (in_array('zone', $levels, true) && $this->hasZone()) {
            $ids = $this->zoneStateIds();
            $none = $this->zoneNone;
            $query->where(function (Builder $q) use ($stateColumn, $ids, $none) {
                $ids === [] ? $q->whereRaw('1 = 0') : $q->whereIn($stateColumn, $ids);
                if ($none) {
                    $q->orWhereNull($stateColumn);
                }
            });
        }
        if (in_array('state', $levels, true) && $this->hasState()) {
            $ids = $this->states;
            $none = $this->stateNone;
            $query->where(function (Builder $q) use ($stateColumn, $ids, $none) {
                $ids === [] ? $q->whereRaw('1 = 0') : $q->whereIn($stateColumn, $ids);
                if ($none) {
                    $q->orWhereNull($stateColumn);
                }
            });
        }
        if ($cityColumn !== null && in_array('city', $levels, true) && $this->hasCity()) {
            $ids = $this->cities;
            $none = $this->cityNone;
            $query->where(function (Builder $q) use ($cityColumn, $ids, $none) {
                $ids === [] ? $q->whereRaw('1 = 0') : $q->whereIn($cityColumn, $ids);
                if ($none) {
                    $q->orWhereNull($cityColumn);
                }
            });
        }

        return $query;
    }

    /**
     * The same rule for one row already in PHP.
     *
     * @param  list<string>  $levels
     */
    public function matches(?int $stateId, ?int $cityId, array $levels = ['zone', 'state', 'city']): bool
    {
        if (in_array('zone', $levels, true) && $this->hasZone()) {
            $ok = ($this->zoneNone && $stateId === null) || ($stateId !== null && in_array($stateId, $this->zoneStateIds(), true));
            if (! $ok) {
                return false;
            }
        }
        if (in_array('state', $levels, true) && $this->hasState()) {
            $ok = ($this->stateNone && $stateId === null) || ($stateId !== null && in_array($stateId, $this->states, true));
            if (! $ok) {
                return false;
            }
        }
        if (in_array('city', $levels, true) && $this->hasCity()) {
            $ok = ($this->cityNone && $cityId === null) || ($cityId !== null && in_array($cityId, $this->cities, true));
            if (! $ok) {
                return false;
            }
        }

        return true;
    }

    /** The chosen values as the query string the front end sends (round-trips through fromInput). @return array<string, string> */
    public function toQuery(): array
    {
        $out = [];
        $zones = array_merge($this->zones, $this->zoneNone ? ['none'] : []);
        $states = array_merge(array_map('strval', $this->states), $this->stateNone ? ['none'] : []);
        $cities = array_merge(array_map('strval', $this->cities), $this->cityNone ? ['none'] : []);
        if ($zones !== []) {
            $out['zone'] = implode(',', $zones);
        }
        if ($states !== []) {
            $out['state'] = implode(',', $states);
        }
        if ($cities !== []) {
            $out['city'] = implode(',', $cities);
        }

        return $out;
    }

    /**
     * The (state, city, count) groups of a query that already carries every NON-geo filter of the list: what GeoFacets turns into honest option counts.
     *
     * @return list<array{state_id: int|null, city_id: int|null, n: int}>
     */
    public static function groups(Builder $base, string $stateColumn, string $cityColumn): array
    {
        return (clone $base)->reorder()->select([])->selectRaw("{$stateColumn} as geo_state_id, {$cityColumn} as geo_city_id, COUNT(*) as geo_n")->groupBy($stateColumn, $cityColumn)->get()
            ->map(fn ($r) => ['state_id' => $r->geo_state_id !== null ? (int) $r->geo_state_id : null, 'city_id' => $r->geo_city_id !== null ? (int) $r->geo_city_id : null, 'n' => (int) $r->geo_n])->all();
    }
}
