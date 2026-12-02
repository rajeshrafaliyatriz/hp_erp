<?php

namespace App\Domain\Geo;

use App\Domain\Signals\Locations\LocationCatalog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Loads the geography reference tables (geo_zones, geo_states, geo_cities, geo_aliases) from a LocationCatalog (the files under resources/data/locations, or a
 * directory geo:refresh built from a newer public release).
 *
 *   - Idempotent. A second run with the same data changes nothing.
 *   - Our ids are never renumbered: a state is matched on (country_code, code), a city on (country_code, source_id) - the dataset's own ids - and updated in place.
 *   - A state or city that disappeared from the source is RETIRED (retired_at), never deleted, so an id stored on a lead stays valid. If a run would retire more than
 *     $retireLimit of a country's rows it refuses (a damaged source file must not retire a country) unless $force.
 *   - dry run (apply = false) reads and counts, writes nothing.
 *
 * The report is plain arrays so the command can print it and a test can read it.
 */
final class GeoImporter
{
    public function __construct(private readonly LocationCatalog $catalog, private readonly float $retireLimit = 0.02)
    {
    }

    /**
     * @param  list<string>  $cityCountries  ISO codes whose cities are loaded (states of EVERY country are loaded unless $allStates is false)
     * @return array<string, mixed>
     */
    public function run(array $cityCountries, bool $apply, bool $allStates = true, bool $force = false): array
    {
        $report = ['ready' => $this->ready(), 'apply' => $apply, 'version' => (string) ($this->catalog->meta()['version'] ?? ''), 'zones' => ['new' => 0, 'same' => 0],
            'states' => ['new' => 0, 'changed' => 0, 'same' => 0, 'retired' => 0], 'cities' => [], 'aliases' => ['new' => 0, 'same' => 0, 'skipped' => 0, 'missing' => []],
            'warnings' => [], 'refused' => false];
        if (! $report['ready']) {
            $report['warnings'][] = 'The geo tables are not there yet: run the migration 2027_01_01_090000_create_geo_reference_tables first.';

            return $report;
        }
        $cityCountries = array_values(array_unique(array_map('strtoupper', $cityCountries)));

        $report['zones'] = $this->zones($apply);

        $countries = $allStates ? array_column($this->catalog->countries(), 'code') : $cityCountries;
        foreach ($countries as $code) {
            $this->states((string) $code, $apply, $force, $report);
        }
        foreach ($cityCountries as $code) {
            $this->cities($code, $apply, $force, $report);
        }
        if (in_array('IN', $countries, true)) {
            $this->aliases($apply, $report);
        }

        return $report;
    }

    public function ready(): bool
    {
        foreach (['geo_zones', 'geo_states', 'geo_cities', 'geo_aliases'] as $table) {
            if (! Schema::hasTable($table)) {
                return false;
            }
        }

        return true;
    }

    /** @return array{new: int, same: int} */
    private function zones(bool $apply): array
    {
        $have = DB::table('geo_zones')->pluck('id', 'code')->all();
        $out = ['new' => 0, 'same' => 0];
        foreach (GeoZones::ZONES as $code => [$name, $sort]) {
            if (isset($have[$code])) {
                $out['same']++;
                continue;
            }
            $out['new']++;
            if ($apply) {
                DB::table('geo_zones')->insert(['code' => $code, 'name' => $name, 'sort_order' => $sort, 'created_at' => now(), 'updated_at' => now()]);
            }
        }

        return $out;
    }

    /** @param  array<string, mixed>  $report */
    private function states(string $country, bool $apply, bool $force, array &$report): void
    {
        $rows = $this->catalog->states($country);
        if ($rows === []) {
            return;
        }
        $zoneIds = $apply || DB::table('geo_zones')->exists() ? DB::table('geo_zones')->pluck('id', 'code')->all() : [];
        $existing = DB::table('geo_states')->where('country_code', $country)->get()->keyBy('code');
        $seen = [];
        $upserts = [];
        foreach ($rows as $s) {
            $code = (string) $s['code'];
            $seen[$code] = true;
            $zone = $country === 'IN' ? (GeoZones::INDIA[$code] ?? null) : null;
            $zoneId = $zone !== null ? ($zoneIds[$zone] ?? null) : null;
            // Cut to the column widths in code: live is not strict and would truncate silently (the longest value in the shipped data is a 45-character kind).
            $row = ['country_code' => $country, 'code' => mb_substr($code, 0, 10), 'name' => mb_substr((string) $s['name'], 0, 120), 'kind' => isset($s['type']) ? mb_substr((string) $s['type'], 0, 60) : null, 'zone_id' => $zoneId,
                'zone_basis' => $zone !== null ? GeoZones::basis($code) : null, 'name_key' => mb_substr(GeoKey::of((string) $s['name']), 0, 120), 'source_version' => $report['version'] ?: null, 'retired_at' => null];
            $old = $existing->get($code);
            if ($old === null) {
                $report['states']['new']++;
            } elseif ($this->differs($old, $row, ['name', 'kind', 'zone_id', 'zone_basis', 'name_key']) || $old->retired_at !== null) {
                $report['states']['changed']++;
            } else {
                $report['states']['same']++;
                continue;
            }
            $upserts[] = $row + ['created_at' => now(), 'updated_at' => now()];
        }
        $gone = $existing->keys()->reject(fn ($c) => isset($seen[$c]))->filter(fn ($c) => $existing[$c]->retired_at === null)->values()->all();
        if ($gone !== [] && count($gone) > max(1, (int) ceil($existing->count() * $this->retireLimit)) && ! $force) {
            $report['refused'] = true;
            $report['warnings'][] = "{$country}: the source no longer lists " . count($gone) . ' of ' . $existing->count() . ' states; not retired (use --force to allow it).';
            $gone = [];
        }
        $report['states']['retired'] += count($gone);
        if (! $apply) {
            return;
        }
        DB::transaction(function () use ($upserts, $gone, $country) {
            foreach (array_chunk($upserts, 500) as $chunk) {
                DB::table('geo_states')->upsert($chunk, ['country_code', 'code'], ['name', 'kind', 'zone_id', 'zone_basis', 'name_key', 'source_version', 'retired_at', 'updated_at']);
            }
            if ($gone !== []) {
                DB::table('geo_states')->where('country_code', $country)->whereIn('code', $gone)->update(['retired_at' => now(), 'updated_at' => now()]);
            }
        });
    }

    /** @param  array<string, mixed>  $report */
    private function cities(string $country, bool $apply, bool $force, array &$report): void
    {
        $groups = $this->catalog->cityGroups($country);
        $out = ['new' => 0, 'changed' => 0, 'same' => 0, 'retired' => 0, 'without_state' => 0];
        if ($groups === []) {
            $report['cities'][$country] = $out;

            return;
        }
        $stateIds = DB::table('geo_states')->where('country_code', $country)->pluck('id', 'code')->all();
        $existing = DB::table('geo_cities')->where('country_code', $country)->get()->keyBy('source_id');
        $seen = [];
        $upserts = [];
        foreach ($groups as $stateCode => $list) {
            $stateId = $stateIds[(string) $stateCode] ?? null;
            if ($stateId === null) {
                if (! $apply && (string) $stateCode !== '' && $this->catalog->state($country, (string) $stateCode) !== null) {
                    $out['new'] += count($list);   // a dry run before the states exist: the state is coming in this same run, so its cities are new
                } else {
                    $out['without_state'] += count($list);   // listed straight under the country, or under a state the data does not know: counted, never guessed
                }
                continue;
            }
            foreach ($list as $c) {
                $sid = (int) $c['id'];
                $seen[$sid] = true;
                $row = ['state_id' => $stateId, 'country_code' => $country, 'name' => mb_substr((string) $c['name'], 0, 150), 'name_key' => mb_substr(GeoKey::of((string) $c['name']), 0, 150), 'source_id' => $sid, 'retired_at' => null];
                $old = $existing->get($sid);
                if ($old === null) {
                    $out['new']++;
                } elseif ($this->differs($old, $row, ['state_id', 'name', 'name_key']) || $old->retired_at !== null) {
                    $out['changed']++;
                } else {
                    $out['same']++;
                    continue;
                }
                $upserts[] = $row + ['created_at' => now(), 'updated_at' => now()];
            }
        }
        $gone = $existing->keys()->reject(fn ($i) => isset($seen[$i]))->filter(fn ($i) => $existing[$i]->retired_at === null)->values()->all();
        if ($gone !== [] && count($gone) > max(1, (int) ceil($existing->count() * $this->retireLimit)) && ! $force) {
            $report['refused'] = true;
            $report['warnings'][] = "{$country}: the source no longer lists " . count($gone) . ' of ' . $existing->count() . ' cities; not retired (use --force to allow it).';
            $gone = [];
        }
        $out['retired'] = count($gone);
        $report['cities'][$country] = $out;
        if (! $apply) {
            return;
        }
        DB::transaction(function () use ($upserts, $gone, $country) {
            foreach (array_chunk($upserts, 500) as $chunk) {
                DB::table('geo_cities')->upsert($chunk, ['country_code', 'source_id'], ['state_id', 'name', 'name_key', 'retired_at', 'updated_at']);
            }
            foreach (array_chunk($gone, 500) as $chunk) {
                DB::table('geo_cities')->where('country_code', $country)->whereIn('source_id', $chunk)->update(['retired_at' => now(), 'updated_at' => now()]);
            }
        });
    }

    /** @param  array<string, mixed>  $report */
    private function aliases(bool $apply, array &$report): void
    {
        $states = DB::table('geo_states')->where('country_code', 'IN')->get()->keyBy('code');
        $have = DB::table('geo_aliases')->where('country_code', 'IN')->get()->mapWithKeys(fn ($a) => [$a->kind . '|' . $a->alias_key => true])->all();
        $rows = [];
        // $target: the row id, 0 when the row is not loaded yet but the data has it (a dry run before the first apply), null when the data does not have it
        $add = function (string $kind, string $alias, ?int $target, string $label) use (&$rows, &$report, $have) {
            $key = GeoKey::of($alias);
            if ($target === null) {
                $report['aliases']['missing'][] = $label;

                return;
            }
            if (isset($have[$kind . '|' . $key])) {
                $report['aliases']['same']++;

                return;
            }
            $report['aliases']['new']++;
            if ($target > 0) {
                $rows[] = ['country_code' => 'IN', 'kind' => $kind, 'alias_key' => $key, 'target_id' => $target, 'created_at' => now(), 'updated_at' => now()];
            }
        };
        foreach (GeoAliasList::STATES as $alias => $code) {
            $state = $states->get($code);
            $inData = $state !== null || $this->catalog->state('IN', $code) !== null;
            $name = $state?->name_key ?? GeoKey::of((string) ($this->catalog->state('IN', $code)['name'] ?? ''));
            if ($inData && GeoKey::of($alias) === $name) {
                $report['aliases']['skipped']++;   // the alias IS the name: nothing to add
                continue;
            }
            $add('state', $alias, $state !== null ? (int) $state->id : ($inData ? 0 : null), "state {$alias} -> {$code}");
        }
        foreach (GeoAliasList::CITIES as $alias => [$name, $code]) {
            $stateId = $states->get($code)?->id;
            $city = $stateId === null ? null : DB::table('geo_cities')->where('state_id', $stateId)->where('name_key', GeoKey::of($name))->first();
            $inData = $city !== null || $this->catalog->city('IN', $code, $name) !== null;
            if ($inData && GeoKey::of($alias) === GeoKey::of($name)) {
                $report['aliases']['skipped']++;
                continue;
            }
            $add('city', $alias, $city !== null ? (int) $city->id : ($inData ? 0 : null), "city {$alias} -> {$name} ({$code})");
        }
        if ($apply && $rows !== []) {
            foreach (array_chunk($rows, 200) as $chunk) {
                DB::table('geo_aliases')->upsert($chunk, ['country_code', 'kind', 'alias_key'], ['target_id', 'updated_at']);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $new
     * @param  list<string>  $fields
     */
    private function differs(object $old, array $new, array $fields): bool
    {
        foreach ($fields as $f) {
            if ((string) ($old->{$f} ?? '') !== (string) ($new[$f] ?? '')) {
                return true;
            }
        }

        return false;
    }
}
