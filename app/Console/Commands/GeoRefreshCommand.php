<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\UsesNamedConnection;
use App\Domain\Geo\GeoCatalog;
use App\Domain\Geo\GeoImporter;
use App\Domain\Geo\GeoReleaseConverter;
use App\Domain\Signals\Locations\LocationCatalog;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;

/**
 * Brings the geography tables up to a NEWER public release of the Countries States Cities Database (dr5hn, ODbL 1.0), on request - never per click.
 *
 *   php artisan geo:refresh --from=<path or https URL of countries+states+cities.json>              DRY RUN (the default): converts the release, shows what would change
 *   php artisan geo:refresh --from=... --apply                                                      writes (ids are never renumbered; what left the source is retired, not deleted)
 *   php artisan geo:refresh --from=... --country=IN,US                                              also the cities of these countries (default: IN)
 *
 * The release is converted into a temporary folder of the same shape as resources/data/locations and read by the ordinary importer, so every safety of geo:import applies: a second run
 * changes nothing, a source that drops more than 2% of a country is refused unless --force. The file shape is the one the project documents; this command was not run against a freshly
 * downloaded release in this build, so read the dry run's counts before --apply. The files under resources/data/locations are NOT changed; commit a newer copy there separately if you want
 * new installs to start from it.
 *
 * Exit code: 0 done or nothing to do, 1 refused (the source looks damaged), 2 the command could not run.
 */
class GeoRefreshCommand extends Command
{
    use UsesNamedConnection;

    protected $signature = 'geo:refresh
        {--from= : Path or https URL of the release file countries+states+cities.json}
        {--country=IN : Comma list of countries whose CITIES are loaded}
        {--apply : Write (default: show what would change)}
        {--force : Allow retiring more than 2 percent of a country rows}
        {--connection= : Connection name. Without it only the dev connection is used; any other host must be named here}';

    protected $description = 'Dry run by default: convert a newer public release of the location data and load it into the geography tables. --apply writes; ids are never renumbered.';

    public function handle(): int
    {
        if (($refusal = $this->useConnection()) !== null) {
            $this->error($refusal);

            return self::INVALID;
        }
        $from = (string) $this->option('from');
        if ($from === '') {
            $this->error('--from is required: the path or https URL of the release file (countries+states+cities.json).');

            return self::INVALID;
        }
        $countries = array_values(array_filter(array_map('trim', explode(',', strtoupper((string) $this->option('country'))))));
        foreach ($countries as $c) {
            if (preg_match('/^[A-Z]{2}$/', $c) !== 1) {
                $this->error("--country: '{$c}' is not a two-letter country code.");

                return self::INVALID;
            }
        }
        @ini_set('memory_limit', '1536M');   // the release is a few tens of megabytes of JSON

        $work = sys_get_temp_dir() . '/geo-refresh-' . bin2hex(random_bytes(4));
        try {
            $file = $from;
            if (preg_match('#^https://#i', $from) === 1) {
                @mkdir($work, 0775, true);
                $file = $work . '/release.json';
                $response = Http::timeout(180)->withOptions(['sink' => $file])->get($from);
                if (! $response->successful()) {
                    $this->error("Could not download {$from} (HTTP {$response->status()}).");

                    return self::INVALID;
                }
            } elseif (! is_file($from)) {
                $this->error("--from: '{$from}' is not a file or an https URL.");

                return self::INVALID;
            }
            $decoded = json_decode((string) file_get_contents($file), true);
            if (! is_array($decoded)) {
                $this->error('The file is not JSON.');

                return self::INVALID;
            }
            $folder = $work . '/data';
            $counts = (new GeoReleaseConverter())->convert($decoded, $folder, 'release ' . date('Y-m-d'));
            unset($decoded);
            $this->line(sprintf('Release read: %d countries, %d states, %d cities.', $counts['countries'], $counts['states'], $counts['cities']));

            $apply = (bool) $this->option('apply');
            $report = (new GeoImporter(new LocationCatalog($folder)))->run($countries, $apply, true, (bool) $this->option('force'));
            GeoCatalog::flush();
            if (! $report['ready']) {
                $this->error($report['warnings'][0] ?? 'The geo tables are not there yet.');

                return self::INVALID;
            }
            $this->line($apply ? 'APPLIED' : 'DRY RUN (nothing written)');
            $this->line(sprintf('states  new %d, changed %d, same %d, retired %d', $report['states']['new'], $report['states']['changed'], $report['states']['same'], $report['states']['retired']));
            foreach ($report['cities'] as $code => $c) {
                $this->line(sprintf('cities %s  new %d, changed %d, same %d, retired %d', $code, $c['new'], $c['changed'], $c['same'], $c['retired']));
            }
            foreach ($report['warnings'] as $w) {
                $this->warn($w);
            }

            return $report['refused'] ? self::FAILURE : self::SUCCESS;
        } catch (\RuntimeException $e) {
            $this->error($e->getMessage());

            return self::INVALID;
        } finally {
            File::deleteDirectory($work);
        }
    }
}
