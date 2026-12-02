<?php

namespace App\Domain\Geo;

/**
 * The Region / State / City options of a filter bar, with counts that never promise rows that are not there.
 *
 * Input: the (state, city, count) groups of the rows that pass EVERY non-geo filter of the list (GeoFilter::groups, or built from a PHP list), and the chosen GeoFilter.
 * The bar is a cascade, so a level is counted with the choices ABOVE it only:
 *
 *   zones   all rows                      -> "North (12)", "Not recorded (3)"
 *   states  rows in the chosen zone(s)    -> "Gujarat (7)"            ("Not recorded" only when no zone is chosen)
 *   cities  rows in the chosen state(s)   -> "Ahmedabad (4)"          (empty until a state is chosen)
 *
 * so choosing an option with its parents kept gives exactly the count it showed (the "honest facet" rule of OutreachFacets, now for three levels; a test checks every option).
 * Shape of an option: {value, label, count}; a state also carries `zone`, a city `state`.
 */
final class GeoFacets
{
    public const CITY_LIMIT = 300;

    /**
     * @param  list<array{state_id: int|null, city_id: int|null, n: int}>  $groups
     * @return array<string, mixed>
     */
    public static function compute(array $groups, GeoFilter $filter): array
    {
        $catalog = GeoCatalog::shared();
        $zoneOf = $catalog->zoneOfState();
        $zoneNames = $catalog->zoneNames();

        // zones: every row
        $zoneCounts = [];
        $zoneNone = 0;
        foreach ($groups as $g) {
            if ($g['state_id'] === null) {
                $zoneNone += $g['n'];
            } elseif (isset($zoneOf[$g['state_id']])) {
                $zoneCounts[$zoneOf[$g['state_id']]] = ($zoneCounts[$zoneOf[$g['state_id']]] ?? 0) + $g['n'];
            }
        }
        $zones = [];
        foreach (GeoZones::ZONES as $code => [$name]) {
            if (($zoneCounts[$code] ?? 0) > 0) {
                $zones[] = ['value' => $code, 'label' => $zoneNames[$code] ?? $name, 'count' => $zoneCounts[$code]];
            }
        }
        if ($zoneNone > 0) {
            $zones[] = ['value' => 'none', 'label' => 'Not recorded', 'count' => $zoneNone];
        }

        // states: the rows that pass the zone choice
        $stateCounts = [];
        $stateNone = 0;
        foreach ($groups as $g) {
            if (! $filter->matches($g['state_id'], $g['city_id'], ['zone'])) {
                continue;
            }
            if ($g['state_id'] === null) {
                $stateNone += $g['n'];
            } else {
                $stateCounts[$g['state_id']] = ($stateCounts[$g['state_id']] ?? 0) + $g['n'];
            }
        }
        $names = $catalog->stateNames(array_keys($stateCounts));
        $states = [];
        foreach ($stateCounts as $id => $n) {
            $states[] = ['value' => (string) $id, 'label' => $names[$id] ?? ('State ' . $id), 'count' => $n, 'zone' => $zoneOf[$id] ?? null];
        }
        usort($states, fn ($a, $b) => strcmp($a['label'], $b['label']));
        if ($stateNone > 0) {
            $states[] = ['value' => 'none', 'label' => 'Not recorded', 'count' => $stateNone, 'zone' => null];
        }

        // cities: the rows that pass the zone and state choices, and only once a real state is chosen
        $cities = [];
        $truncated = false;
        if ($filter->states !== []) {
            $cityCounts = [];
            $cityState = [];
            $cityNone = 0;
            foreach ($groups as $g) {
                if (! $filter->matches($g['state_id'], $g['city_id'], ['zone', 'state'])) {
                    continue;
                }
                if ($g['city_id'] === null) {
                    $cityNone += $g['n'];
                } else {
                    $cityCounts[$g['city_id']] = ($cityCounts[$g['city_id']] ?? 0) + $g['n'];
                    $cityState[$g['city_id']] = $g['state_id'];
                }
            }
            arsort($cityCounts);
            $truncated = count($cityCounts) > self::CITY_LIMIT;
            $cityCounts = array_slice($cityCounts, 0, self::CITY_LIMIT, true);
            $cityNames = $catalog->cityNames(array_keys($cityCounts));
            foreach ($cityCounts as $id => $n) {
                $cities[] = ['value' => (string) $id, 'label' => $cityNames[$id] ?? ('City ' . $id), 'count' => $n, 'state' => isset($cityState[$id]) ? (string) $cityState[$id] : null];
            }
            usort($cities, fn ($a, $b) => $b['count'] <=> $a['count'] ?: strcmp($a['label'], $b['label']));
            if ($cityNone > 0) {
                $cities[] = ['value' => 'none', 'label' => 'Not recorded', 'count' => $cityNone, 'state' => null];
            }
        }

        return ['available' => true, 'zones' => $zones, 'states' => $states, 'cities' => $cities, 'cities_truncated' => $truncated, 'selected' => $filter->toQuery()];
    }

    /** What a list answers when the geography is not set up on this host: the filter bar hides itself. @return array<string, mixed> */
    public static function unavailable(): array
    {
        return ['available' => false, 'zones' => [], 'states' => [], 'cities' => [], 'cities_truncated' => false, 'selected' => []];
    }
}
