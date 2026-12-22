<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\UsesNamedConnection;
use App\Domain\Geo\GeoCatalog;
use App\Domain\Geo\GeoImporter;
use App\Domain\Signals\Locations\LocationCatalog;
use Illuminate\Console\Command;

/**
 * Loads the geography reference tables from the location files shipped with the application (resources/data/locations; the Countries States Cities Database, ODbL 1.0).
 *
 *   php artisan geo:import                      DRY RUN (the default): says what it would add or change, writes nothing
 *   php artisan geo:import --apply              writes: the six zones, the states of every country, the cities of India
 *   php artisan geo:import --country=IN,US      also load the cities of these countries
 *   php artisan geo:import --dir=<folder>       read another folder of the same shape (geo:refresh builds one)
 *   php artisan geo:import --connection=live    run on another host (named on purpose; without it only the dev host is used)
 *
 * Idempotent: a second run changes nothing. Our ids are never renumbered; a state or city that left the source is retired, never deleted; a run that would retire more than 2% of a
 * country's rows refuses unless --force. DB-RULES item 8: dry run by default, --apply to write, counts printed, a re-run changes nothing.
 *
 * Exit code: 0 done or nothing to do, 1 refused (the source looks damaged), 2 the command could not run (bad option, refused host, tables missing).
 */
class GeoImportCommand extends Command
{
    use UsesNamedConnection;

    protected $signature = 'geo:import
        {--country=IN : Comma list of countries whose CITIES are loaded (states of every country are always loaded unless --no-all-states)}
        {--no-all-states : Load states only for the countries named in --country}
        {--dir= : Read this folder instead of resources/data/locations}
        {--apply : Write (default: show what would change)}
        {--force : Allow retiring more than 2 percent of a country rows}
        {--connection= : Connection name. Without it only the dev connection is used; any other host must be named here}';

    protected $description = 'Dry run by default: load the zones, states and cities of the geography reference tables from the shipped location files. --apply writes; ids are never renumbered.';

    public function handle(): int
    {
        if (($refusal = $this->useConnection()) !== null) {
            $this->error($refusal);

            return self::INVALID;
        }
        $countries = array_values(array_filter(array_map('trim', explode(',', strtoupper((string) $this->option('country'))))));
        foreach ($countries as $c) {
            if (preg_match('/^[A-Z]{2}$/', $c) !== 1) {
                $this->error("--country: '{$c}' is not a two-letter country code.");

                return self::INVALID;
            }
        }
        $dir = $this->option('dir');
        if (is_string($dir) && $dir !== '' && ! is_dir($dir)) {
            $this->error("--dir: '{$dir}' is not a folder.");

            return self::INVALID;
        }
        $catalog = is_string($dir) && $dir !== '' ? new LocationCatalog($dir) : LocationCatalog::shared();
        $apply = (bool) $this->option('apply');

        $report = (new GeoImporter($catalog))->run($countries, $apply, ! (bool) $this->option('no-all-states'), (bool) $this->option('force'));
        GeoCatalog::flush();

        $this->line(($apply ? 'APPLIED' : 'DRY RUN (nothing written)') . ' - data version ' . ($report['version'] ?: 'unknown'));
        if (! $report['ready']) {
            foreach ($report['warnings'] as $w) {
                $this->error($w);
            }

            return self::INVALID;
        }
        $this->line(sprintf('zones   new %d, same %d', $report['zones']['new'], $report['zones']['same']));
        $this->line(sprintf('states  new %d, changed %d, same %d, retired %d', $report['states']['new'], $report['states']['changed'], $report['states']['same'], $report['states']['retired']));
        foreach ($report['cities'] as $code => $c) {
            $this->line(sprintf('cities %s  new %d, changed %d, same %d, retired %d, without a state %d', $code, $c['new'], $c['changed'], $c['same'], $c['retired'], $c['without_state']));
        }
        $this->line(sprintf('aliases new %d, same %d, equal to the name %d', $report['aliases']['new'], $report['aliases']['same'], $report['aliases']['skipped']));
        foreach ($report['aliases']['missing'] as $m) {
            $this->warn("alias target not in the data, not loaded: {$m}");
        }
        foreach ($report['warnings'] as $w) {
            $this->warn($w);
        }

        return $report['refused'] ? self::FAILURE : self::SUCCESS;
    }
}
