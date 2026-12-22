<?php

namespace App\Domain\Geo;

/**
 * Turns the public release file of the Countries States Cities Database (dr5hn, ODbL 1.0: `countries+states+cities.json`, one array of countries, each with `states`, each with `cities`)
 * into the folder shape the application reads (resources/data/locations: countries.json, states/<CC>.json, cities/<CC>.json, meta.json), so geo:refresh can run the ordinary importer on it.
 *
 * The shape below is what that project documents (iso2, iso3, name, emoji, states[state_code, name, type, cities[id, name]]); it was NOT checked against a freshly downloaded release in this
 * build, which is why geo:refresh is a dry run until a person has read its counts. convert() refuses a file that does not look like it (no country, no two-letter code, almost no states)
 * instead of writing a half-empty folder.
 */
final class GeoReleaseConverter
{
    /**
     * @param  array<int, array<string, mixed>>  $countries  the decoded release
     * @return array{countries: int, states: int, cities: int}
     */
    public function convert(array $countries, string $outDir, string $version): array
    {
        $outCountries = [];
        $stateCount = 0;
        $cityCount = 0;
        if (count($countries) < 200) {
            throw new \RuntimeException('The file lists only ' . count($countries) . ' countries; a release has about 250. Not converted.');
        }
        @mkdir($outDir . '/states', 0775, true);
        @mkdir($outDir . '/cities', 0775, true);
        foreach ($countries as $c) {
            $code = strtoupper((string) ($c['iso2'] ?? $c['code'] ?? ''));
            if (preg_match('/^[A-Z]{2}$/', $code) !== 1) {
                throw new \RuntimeException('A country in the file has no two-letter code (iso2): ' . json_encode(array_intersect_key($c, array_flip(['id', 'name']))) . '. Not converted.');
            }
            $states = [];
            $cities = [];
            foreach ((array) ($c['states'] ?? []) as $s) {
                $stateCode = (string) ($s['state_code'] ?? $s['code'] ?? '');
                if ($stateCode === '' || ! isset($s['name'])) {
                    continue;
                }
                $states[] = ['code' => $stateCode, 'name' => (string) $s['name'], 'type' => $s['type'] ?? null];
                foreach ((array) ($s['cities'] ?? []) as $city) {
                    if (isset($city['id'], $city['name'])) {
                        $cities[$stateCode][] = ['id' => (int) $city['id'], 'name' => (string) $city['name']];
                        $cityCount++;
                    }
                }
                $cities[$stateCode] ??= [];
            }
            $stateCount += count($states);
            $outCountries[] = ['code' => $code, 'iso3' => (string) ($c['iso3'] ?? ''), 'name' => (string) ($c['name'] ?? $code), 'emoji' => $c['emoji'] ?? null, 'has_states' => $states !== []];
            $this->put("{$outDir}/states/{$code}.json", $states);
            $this->put("{$outDir}/cities/{$code}.json", (object) $cities);
        }
        if ($stateCount < 3000) {
            throw new \RuntimeException("The file lists only {$stateCount} states; a release has about 5,000. Not converted.");
        }
        $this->put($outDir . '/countries.json', $outCountries);
        $this->put($outDir . '/meta.json', ['source' => 'Countries States Cities Database (dr5hn) release file', 'version' => $version, 'licence' => 'ODbL-1.0',
            'counts' => ['countries' => count($outCountries), 'states' => $stateCount, 'cities' => $cityCount]]);

        return ['countries' => count($outCountries), 'states' => $stateCount, 'cities' => $cityCount];
    }

    private function put(string $file, mixed $data): void
    {
        file_put_contents($file, json_encode($data, JSON_UNESCAPED_UNICODE));
    }
}
