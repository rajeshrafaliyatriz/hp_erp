<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\UsesNamedConnection;
use App\Domain\Geo\GeoBackfiller;
use App\Domain\Geo\GeoCatalog;
use App\Domain\Geo\GeoResolver;
use Illuminate\Console\Command;

/**
 * Fills the state and city ids of rows that existed before the geography columns (Docs/agentic-crm/briefs/GEO-CONTRACT.md part 4; DB-RULES item 8).
 *
 *   php artisan geo:backfill                           DRY RUN (the default): per table, how many rows would be matched, how many words could not be, and the 20 most common unmatched texts
 *   php artisan geo:backfill --entity=lead,company     only these (company, signal_contact, gtm_account, signal, lead, organization, contact, opportunity)
 *   php artisan geo:backfill --apply                   writes, only into NULL ids, and saves the before-image (the ids written) to --save
 *   php artisan geo:backfill --undo=<saved file>       puts those rows back to NULL (only while they still say `backfill`)
 *   php artisan geo:backfill --connection=live         another host, named on purpose (without it only the dev host is used)
 *
 * It never overwrites an id or a word that is there, never guesses an ambiguous city (Aurangabad), and leaves what it cannot match exactly as it was: those rows show as Not recorded in the
 * filters. A re-run writes nothing new. The summary (and, with --apply, the ids written) is saved as JSON for Docs/agentic-crm/_evidence/.
 *
 * Exit code: 0 done or nothing to do, 2 the command could not run (bad option, refused host, tables missing).
 */
class GeoBackfillCommand extends Command
{
    use UsesNamedConnection;

    protected $signature = 'geo:backfill
        {--entity= : Comma list of record kinds (default: all)}
        {--limit= : Look at no more than this many rows per kind}
        {--apply : Write (default: show what would be written)}
        {--save= : File to save the summary and the written ids to (default: storage/app/geo-backfill-<time>.json)}
        {--undo= : A file saved by an earlier --apply: put those rows back to NULL}
        {--connection= : Connection name. Without it only the dev connection is used; any other host must be named here}';

    protected $description = 'Dry run by default: fill the state and city ids of existing rows from the place words they already hold (certain matches only, NULL ids only). --apply writes and saves the before-image.';

    public function handle(): int
    {
        if (($refusal = $this->useConnection()) !== null) {
            $this->error($refusal);

            return self::INVALID;
        }
        if (! GeoCatalog::ready()) {
            $this->error('The geo tables are not there: run the migration 2027_01_01_090000_create_geo_reference_tables and geo:import first.');

            return self::INVALID;
        }
        $backfiller = new GeoBackfiller(new GeoResolver(GeoCatalog::shared()));

        $undo = $this->option('undo');
        if (is_string($undo) && $undo !== '') {
            $saved = is_file($undo) ? json_decode((string) file_get_contents($undo), true) : null;
            if (! is_array($saved) || ! isset($saved['entities']) || ! is_array($saved['entities'])) {
                $this->error("--undo: '{$undo}' is not a file saved by geo:backfill --apply.");

                return self::INVALID;
            }
            foreach ($backfiller->undo($saved['entities']) as $entity => $n) {
                $this->line(sprintf('%-15s %d rows put back to NULL', $entity, $n));
            }

            return self::SUCCESS;
        }

        $entities = array_values(array_filter(array_map('trim', explode(',', (string) $this->option('entity')))));
        $entities = $entities === [] ? GeoBackfiller::ORDER : $entities;
        $unknown = array_diff($entities, GeoBackfiller::ORDER);
        if ($unknown !== []) {
            $this->error('--entity: unknown kind(s) ' . implode(', ', $unknown) . '. Known: ' . implode(', ', GeoBackfiller::ORDER) . '.');

            return self::INVALID;
        }
        $limit = $this->option('limit');
        if ($limit !== null && $limit !== '' && (! ctype_digit((string) $limit) || (int) $limit <= 0)) {
            $this->error('--limit must be a whole number above 0.');

            return self::INVALID;
        }
        $apply = (bool) $this->option('apply');

        $report = $backfiller->run($entities, $apply, $limit === null || $limit === '' ? null : (int) $limit);

        $this->line($apply ? 'APPLIED' : 'DRY RUN (nothing written)');
        $this->line(sprintf('%-15s %8s %8s %8s %8s %9s %8s %8s', 'kind', 'checked', 'parent', 'city', 'state', 'unmatched', 'no text', $apply ? 'written' : 'to write'));
        foreach ($report as $entity => $r) {
            if (! $r['ready']) {
                $this->warn(sprintf('%-15s skipped: the geo columns are not on %s yet', $entity, $r['table']));
                continue;
            }
            $this->line(sprintf('%-15s %8d %8d %8d %8d %9d %8d %8d', $entity, $r['checked'], $r['from_parent'], $r['matched_city'], $r['matched_state'], $r['unmatched'], $r['no_text'], $r['written']));
            foreach (array_slice($r['samples'], 0, 5) as $s) {
                $this->line(sprintf('    not matched (%d rows): %s', $s['rows'], $s['text']));
            }
        }

        $file = $this->option('save');
        $file = is_string($file) && $file !== '' ? $file : storage_path('app/geo-backfill-' . date('Ymd-His') . ($apply ? '' : '-dryrun') . '.json');
        @mkdir(dirname($file), 0775, true);
        file_put_contents($file, json_encode(['applied' => $apply, 'at' => date('c'), 'host' => (string) config('database.default'), 'entities' => $report], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        $this->line("Summary saved to {$file}");

        return self::SUCCESS;
    }
}
