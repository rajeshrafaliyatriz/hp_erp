<?php

namespace App\Domain\Geo;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Reads the geography reference tables (geo_zones / geo_states / geo_cities). Everything that needs "the states of India", "the zone of this state" or "the name of city 123" asks here,
 * so a query is written once. Reads only; geo:import is the one writer.
 *
 * ready() is false until the migration has run: every caller treats that as "not set up" (no filter bar, no ids) instead of failing, so the backend can deploy before the database step.
 * Retired rows (retired_at) are not offered in a picker but are still found by id, so an id stored long ago still shows its name.
 */
final class GeoCatalog
{
    /** What this process has learned, kept PER APPLICATION (a test starts a new application and a new database, so nothing learned about the old one may leak into it). @var \WeakMap<object, \stdClass>|null */
    private static ?\WeakMap $bags = null;

    /** @var array<string, array<int, array<string, mixed>>> */
    private array $stateRows = [];

    /** @var array<int, object|null> */
    private array $stateById = [];

    /** @var array<int, object|null> */
    private array $cityById = [];

    /** @var array<string, string>|null state id => zone code */
    private ?array $zoneOfState = null;

    private static function bag(): \stdClass
    {
        self::$bags ??= new \WeakMap();

        return self::$bags[app()] ??= new \stdClass();
    }

    public static function ready(): bool
    {
        $bag = self::bag();

        return $bag->ready ??= Schema::hasTable('geo_states') && Schema::hasTable('geo_cities') && Schema::hasTable('geo_zones') && Schema::hasTable('geo_aliases');
    }

    /** Forget what was learned about the tables (a test that creates them, a command that just did). */
    public static function flush(): void
    {
        self::$bags ??= new \WeakMap();
        unset(self::$bags[app()]);
    }

    /** One catalogue per application (its small caches), rebuilt after flush(). */
    public static function shared(): self
    {
        $bag = self::bag();

        return $bag->shared ??= new self();
    }

    /** @return list<array{code: string, name: string}> */
    public function zones(): array
    {
        if (! self::ready()) {
            return [];
        }

        return DB::table('geo_zones')->orderBy('sort_order')->get(['code', 'name'])->map(fn ($z) => ['code' => (string) $z->code, 'name' => (string) $z->name])->all();
    }

    /**
     * States of a country, for a picker: [{id, code, name, zone, zone_name}], zone and zone_name null outside India. Retired rows left out.
     *
     * @return list<array<string, mixed>>
     */
    public function states(string $country = 'IN', ?string $zone = null): array
    {
        if (! self::ready()) {
            return [];
        }
        $country = strtoupper($country);
        $rows = $this->stateRows[$country] ??= DB::table('geo_states as s')->leftJoin('geo_zones as z', 'z.id', '=', 's.zone_id')
            ->where('s.country_code', $country)->whereNull('s.retired_at')->orderBy('s.name')
            ->get(['s.id', 's.code', 's.name', 's.kind', 'z.code as zone', 'z.name as zone_name'])
            ->map(fn ($s) => ['id' => (int) $s->id, 'code' => (string) $s->code, 'name' => (string) $s->name, 'kind' => $s->kind, 'zone' => $s->zone, 'zone_name' => $s->zone_name])->all();
        if ($zone !== null && $zone !== '') {
            return array_values(array_filter($rows, fn ($s) => $s['zone'] === $zone));
        }

        return $rows;
    }

    public function state(int $id): ?object
    {
        if (! self::ready()) {
            return null;
        }

        return array_key_exists($id, $this->stateById) ? $this->stateById[$id] : ($this->stateById[$id] = DB::table('geo_states')->where('id', $id)->first());
    }

    public function city(int $id): ?object
    {
        if (! self::ready()) {
            return null;
        }

        return array_key_exists($id, $this->cityById) ? $this->cityById[$id] : ($this->cityById[$id] = DB::table('geo_cities')->where('id', $id)->first());
    }

    /**
     * Cities of one state, names that begin with the typed text first, bounded (a screen never receives a whole state).
     *
     * @return array{items: list<array{id: int, name: string, source_id: int}>, total: int, truncated: bool}
     */
    public function cities(int $stateId, ?string $query = null, int $limit = 50): array
    {
        if (! self::ready()) {
            return ['items' => [], 'total' => 0, 'truncated' => false];
        }
        $limit = max(1, min(500, $limit));
        $key = GeoKey::of($query);
        $base = DB::table('geo_cities')->where('state_id', $stateId)->whereNull('retired_at');
        if ($key !== '') {
            $base->where('name_key', 'like', '%' . $key . '%');   // GeoKey leaves only a-z, 0-9 and spaces: nothing to escape in LIKE
        }
        $total = (clone $base)->count();
        $rows = $base->orderByRaw('CASE WHEN name_key LIKE ? THEN 0 ELSE 1 END', [$key === '' ? '%' : $key . '%'])
            ->orderBy('name')->limit($limit)->get(['id', 'name', 'source_id']);

        return ['items' => $rows->map(fn ($c) => ['id' => (int) $c->id, 'name' => (string) $c->name, 'source_id' => (int) $c->source_id])->all(), 'total' => $total, 'truncated' => $total > $limit];
    }

    /**
     * Names for many ids in one query (a facet lists dozens), retired rows included.
     *
     * @param  list<int>  $ids
     * @return array<int, string>
     */
    public function stateNames(array $ids): array
    {
        return $this->namesOf('geo_states', $ids);
    }

    /** @param  list<int>  $ids  @return array<int, string> */
    public function cityNames(array $ids): array
    {
        return $this->namesOf('geo_cities', $ids);
    }

    /** @param  list<int>  $ids  @return array<int, string> */
    private function namesOf(string $table, array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if ($ids === [] || ! self::ready()) {
            return [];
        }
        $out = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            foreach (DB::table($table)->whereIn('id', $chunk)->get(['id', 'name']) as $row) {
                $out[(int) $row->id] = (string) $row->name;
            }
        }

        return $out;
    }

    /** @return array<int, string> state id => zone code (India), every state that has a zone. */
    public function zoneOfState(): array
    {
        if (! self::ready()) {
            return [];
        }

        return $this->zoneOfState ??= DB::table('geo_states as s')->join('geo_zones as z', 'z.id', '=', 's.zone_id')->pluck('z.code', 's.id')->map(fn ($c) => (string) $c)->all();
    }

    /**
     * The ids of every state in these zones.
     *
     * @param  list<string>  $zoneCodes
     * @return list<int>
     */
    public function stateIdsOfZones(array $zoneCodes): array
    {
        $want = array_flip($zoneCodes);
        $out = [];
        foreach ($this->zoneOfState() as $stateId => $zone) {
            if (isset($want[$zone])) {
                $out[] = (int) $stateId;
            }
        }

        return $out;
    }

    /** @return array<string, string> zone code => name */
    public function zoneNames(): array
    {
        return array_column($this->zones(), 'name', 'code');
    }
}
