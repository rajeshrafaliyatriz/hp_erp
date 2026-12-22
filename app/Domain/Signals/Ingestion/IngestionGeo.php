<?php

namespace App\Domain\Signals\Ingestion;

use App\Domain\Geo\GeoCatalog;
use App\Domain\Geo\GeoFacets;
use App\Domain\Geo\GeoFilter;
use App\Domain\Geo\GeoWriter;
use App\Domain\Geo\GeoZones;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The Region > State > City filter on the Ingestion Engine's lists (GEO-CONTRACT 2.2): the sources (documents, links, posts) and the findings read from them.
 *
 * Neither a source nor a finding has a place of its own. What links them to a place is the SIGNALS a source produced: g2g_company_opportunities.ingestion_source_id. A finding records
 * only its source (g2g_ingestion_findings.source_id; there is no column that points at a signal), so a finding's place is the place of the signals of ITS source. One source can give
 * signals in several places, so a row has a SET of places and the rule is the one rule everywhere:
 *   - a row passes the filter when ANY ONE of its signals' (state, city) matches EVERY level chosen (zone, state and city together, on the same signal);
 *   - a row whose source produced no signal has no place: it is "Not recorded";
 *   - an option's count is the number of ROWS that have a signal matching the choices above its level and equal to the option - a row is counted once per option however many
 *     signals it has there - so choosing an option with its parents kept lists exactly its count.
 * A host that has not run the database step (no id columns on the signals) ignores the filter and answers `available: false`.
 */
final class IngestionGeo
{
    /** Can this host filter by place at all? */
    public static function can(): bool
    {
        return GeoCatalog::ready() && GeoWriter::ready('signal');
    }

    /**
     * The distinct places of the signals each source produced.
     *
     * @param  list<int>  $sourceIds
     * @return array<int, list<array{state: ?int, city: ?int}>> source id => places (a source with no signal is absent)
     */
    public static function placesBySource(int $tenant, array $sourceIds): array
    {
        $cols = GeoWriter::columns('signal');
        if ($sourceIds === [] || ! self::can()) {
            return [];
        }
        $out = [];
        foreach (array_chunk(array_values(array_unique(array_map('intval', $sourceIds))), 500) as $chunk) {
            $rows = DB::table('g2g_company_opportunities')->where('sub_institute_id', $tenant)->whereIn('ingestion_source_id', $chunk)
                ->select(['ingestion_source_id', $cols['state'] . ' as geo_state', $cols['city'] . ' as geo_city'])->distinct()->get();
            foreach ($rows as $r) {
                $out[(int) $r->ingestion_source_id][] = ['state' => $r->geo_state !== null ? (int) $r->geo_state : null, 'city' => $r->geo_city !== null ? (int) $r->geo_city : null];
            }
        }

        return $out;
    }

    /**
     * The place keys of a row: `places` (each {state_id, city_id, place}), `place` (the words, "; " between several, null when none) and, when every signal of the source is in the
     * same place, its `state_id` / `city_id`. Nothing on a host that has not run the database step.
     *
     * @param  list<array{state: ?int, city: ?int}>  $places
     * @return array<string, mixed>
     */
    public static function keys(array $places): array
    {
        if (! self::can()) {
            return [];
        }
        $catalog = GeoCatalog::shared();
        $list = [];
        foreach ($places as $p) {
            $city = $p['city'] !== null ? $catalog->city($p['city']) : null;
            $state = $p['state'] !== null ? $catalog->state($p['state']) : ($city !== null ? $catalog->state((int) $city->state_id) : null);
            $label = implode(', ', array_filter([$city->name ?? null, $state->name ?? null]));
            if ($label !== '') {
                $list[] = ['state_id' => $p['state'], 'city_id' => $p['city'], 'place' => $label];
            }
        }
        $single = count($places) === 1;

        return [
            'state_id' => $single ? $places[0]['state'] : null, 'city_id' => $single ? $places[0]['city'] : null,
            'place' => $list === [] ? null : implode('; ', array_column($list, 'place')), 'places' => $list,
        ];
    }

    /**
     * Narrows a query of rows that carry a source id column to the rows with a signal in the chosen place; a row with no signal at all passes when the filter allows "Not recorded"
     * at every level it chooses.
     */
    public static function narrow(Builder $query, string $sourceIdColumn, int $tenant, GeoFilter $filter): void
    {
        $signals = fn (Builder $s) => $s->select(DB::raw(1))->from('g2g_company_opportunities as gso')->whereColumn('gso.ingestion_source_id', $sourceIdColumn)->where('gso.sub_institute_id', $tenant);
        $cols = GeoWriter::columns('signal');
        $noneOk = (! $filter->hasZone() || $filter->zoneNone) && (! $filter->hasState() || $filter->stateNone) && (! $filter->hasCity() || $filter->cityNone);
        $query->where(function ($w) use ($signals, $filter, $cols, $noneOk) {
            $w->whereExists(function ($s) use ($signals, $filter, $cols) {
                $signals($s);
                $filter->apply($s, 'gso.' . $cols['state'], 'gso.' . $cols['city']);
            });
            if ($noneOk) {
                $w->orWhereNotExists(fn ($s) => $signals($s));
            }
        });
    }

    /**
     * The options with honest counts, over rows each given as its list of places (an empty list = a row with no signal = Not recorded). Same shape as GeoFacets::compute.
     *
     * @param  list<list<array{state: ?int, city: ?int}>>  $rows
     * @return array<string, mixed>
     */
    public static function facets(array $rows, GeoFilter $filter): array
    {
        $catalog = GeoCatalog::shared();
        $zoneOf = $catalog->zoneOfState();
        $zoneNames = $catalog->zoneNames();
        $zoneCounts = [];
        $zoneNone = 0;
        $stateCounts = [];
        $stateNone = 0;
        $cityCounts = [];
        $cityState = [];
        $cityNone = 0;
        foreach ($rows as $places) {
            $places = $places === [] ? [['state' => null, 'city' => null]] : $places;
            $zones = [];
            $states = [];
            $cities = [];
            foreach ($places as $p) {
                // zones: every signal; states: the signals in the chosen zone(s); cities: the signals in the chosen zone(s) and state(s), once a real state is chosen
                if ($p['state'] === null) {
                    $zones['none'] = true;
                } elseif (isset($zoneOf[$p['state']])) {
                    $zones[$zoneOf[$p['state']]] = true;
                }
                if ($filter->matches($p['state'], $p['city'], ['zone'])) {
                    $p['state'] === null ? $states['none'] = true : $states[$p['state']] = true;
                }
                if ($filter->states !== [] && $filter->matches($p['state'], $p['city'], ['zone', 'state'])) {
                    if ($p['city'] === null) {
                        $cities['none'] = true;
                    } else {
                        $cities[$p['city']] = true;
                        $cityState[$p['city']] = $p['state'];
                    }
                }
            }
            foreach (array_keys($zones) as $z) {
                $z === 'none' ? $zoneNone++ : $zoneCounts[$z] = ($zoneCounts[$z] ?? 0) + 1;
            }
            foreach (array_keys($states) as $s) {
                $s === 'none' ? $stateNone++ : $stateCounts[$s] = ($stateCounts[$s] ?? 0) + 1;
            }
            foreach (array_keys($cities) as $c) {
                $c === 'none' ? $cityNone++ : $cityCounts[$c] = ($cityCounts[$c] ?? 0) + 1;
            }
        }

        $zoneOptions = [];
        foreach (GeoZones::ZONES as $code => [$name]) {
            if (($zoneCounts[$code] ?? 0) > 0) {
                $zoneOptions[] = ['value' => $code, 'label' => $zoneNames[$code] ?? $name, 'count' => $zoneCounts[$code]];
            }
        }
        if ($zoneNone > 0) {
            $zoneOptions[] = ['value' => 'none', 'label' => 'Not recorded', 'count' => $zoneNone];
        }
        $stateNames = $catalog->stateNames(array_keys($stateCounts));
        $stateOptions = [];
        foreach ($stateCounts as $id => $n) {
            $stateOptions[] = ['value' => (string) $id, 'label' => $stateNames[$id] ?? ('State ' . $id), 'count' => $n, 'zone' => $zoneOf[$id] ?? null];
        }
        usort($stateOptions, fn ($a, $b) => strcmp($a['label'], $b['label']));
        if ($stateNone > 0) {
            $stateOptions[] = ['value' => 'none', 'label' => 'Not recorded', 'count' => $stateNone, 'zone' => null];
        }
        arsort($cityCounts);
        $truncated = count($cityCounts) > GeoFacets::CITY_LIMIT;
        $cityCounts = array_slice($cityCounts, 0, GeoFacets::CITY_LIMIT, true);
        $cityNames = $catalog->cityNames(array_keys($cityCounts));
        $cityOptions = [];
        foreach ($cityCounts as $id => $n) {
            $cityOptions[] = ['value' => (string) $id, 'label' => $cityNames[$id] ?? ('City ' . $id), 'count' => $n, 'state' => isset($cityState[$id]) ? (string) $cityState[$id] : null];
        }
        usort($cityOptions, fn ($a, $b) => $b['count'] <=> $a['count'] ?: strcmp($a['label'], $b['label']));
        if ($cityNone > 0) {
            $cityOptions[] = ['value' => 'none', 'label' => 'Not recorded', 'count' => $cityNone, 'state' => null];
        }

        return ['available' => true, 'zones' => $zoneOptions, 'states' => $stateOptions, 'cities' => $cityOptions, 'cities_truncated' => $truncated, 'selected' => $filter->toQuery()];
    }
}
