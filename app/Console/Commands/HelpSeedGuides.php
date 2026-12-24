<?php

namespace App\Console\Commands;

use App\Services\Help\HelpGuideManifest;
use App\Services\Help\HelpGuideRefusal;
use App\Services\Help\HelpGuideSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Puts the platform guides into the Document Library of the master organisation and places them (Docs/platform-services/help-guide/02-CONTRACT.md section 6; DB-RULES.md item 8).
 *
 *   php artisan help:seed-guides                          DRY RUN (the default) on `mysql`: prints, per guide, what it would create, change or leave. Reads only: no file, no folder, no row.
 *   php artisan help:seed-guides --apply                  writes, one transaction per guide, and saves an UNDO FILE after every guide (storage/app/help-guides/undo-<connection>-<time>.json)
 *   php artisan help:seed-guides --rollback=<file>        DRY RUN of the undo: prints what it would put back. Add --apply to do it.
 *   --connection=<name>                                   mysql (the default), live or db3
 *   --manifest=<file>                                     default Docs/platform-services/help-guide/output/manifest.json
 *   --i-confirm-db3                                       required, as well as --apply, to WRITE on live / db3 (the shared production database); the lead passes it only after the owner agrees
 *
 * Refused outright: a connection that is not in config('help_guides.seed_connections'); a write on live / db3 (by name, or by being the same host) without --i-confirm-db3.
 * A guide that is in the library with this command's key but no longer in the manifest is reported and never deleted. Run it twice and the second run says "same" for everything.
 *
 * The one deliberate difference from the contract's wording: `--rollback` is a dry run too until `--apply` is given, because an undo that writes is a write and this command's rule is that
 * nothing writes unless --apply says so.
 */
class HelpSeedGuides extends Command
{
    protected $signature = 'help:seed-guides
        {--connection=mysql : mysql, live or db3}
        {--manifest= : The manifest.json Track C built (default: config help_guides.manifest)}
        {--apply : Write (default: show what would be written)}
        {--rollback= : An undo file to restore from (dry run unless --apply is given too)}
        {--i-confirm-db3 : Needed with --apply to write on live / db3}';

    protected $description = 'Dry run by default: put the platform help guides of a manifest into the master organisation\'s Document Library and place them. --apply writes, --rollback=<file> undoes.';

    public function handle(): int
    {
        $name = (string) $this->option('connection');
        $apply = (bool) $this->option('apply');
        $rollback = $this->option('rollback');
        $rollback = is_string($rollback) && $rollback !== '' ? $rollback : null;

        $refusal = $this->refusal($name, $apply);
        if ($refusal !== null) {
            $this->error($refusal);

            return self::INVALID;
        }

        $previous = DB::getDefaultConnection();
        DB::setDefaultConnection($name);

        try {
            return $rollback !== null ? $this->undo($rollback, $name, $apply) : $this->seed($name, $apply);
        } catch (HelpGuideRefusal $refused) {
            $this->error($refused->sentence);

            return self::FAILURE;
        } catch (Throwable $failure) {
            report($failure);
            $this->error('Stopped by an error: ' . $failure->getMessage());

            return self::FAILURE;
        } finally {
            DB::setDefaultConnection($previous);
        }
    }

    /** Why this run may not go on, or null. */
    private function refusal(string $name, bool $apply): ?string
    {
        if (! in_array($name, (array) config('help_guides.seed_connections', []), true) || ! is_array(config("database.connections.{$name}"))) {
            return "The connection \"{$name}\" is not one this command works on (" . implode(', ', (array) config('help_guides.seed_connections', [])) . '). Nothing was done.';
        }

        if ($apply && $this->isDb3($name) && ! $this->option('i-confirm-db3')) {
            return "\"{$name}\" is the shared live database (db3). Writing there needs --i-confirm-db3 as well as --apply, and the owner's agreement. Nothing was done.";
        }

        return null;
    }

    /** db3 by name, or by being the same host and database as one of them: a second name for the same server is still that server. */
    private function isDb3(string $name): bool
    {
        if (in_array($name, (array) config('help_guides.db3_connections', []), true)) {
            return true;
        }

        $mine = (array) config("database.connections.{$name}");
        foreach ((array) config('help_guides.db3_connections', []) as $db3) {
            $theirs = (array) config("database.connections.{$db3}");
            if (($mine['host'] ?? null) !== null && $mine['host'] !== '' && ($mine['host'] ?? null) === ($theirs['host'] ?? null) && ($mine['database'] ?? null) === ($theirs['database'] ?? null)) {
                return true;
            }
        }

        return false;
    }

    private function seed(string $name, bool $apply): int
    {
        $path = (string) ($this->option('manifest') ?: base_path((string) config('help_guides.manifest')));
        $manifest = HelpGuideManifest::read($path);

        $this->line('help:seed-guides - ' . ($apply ? 'APPLY' : 'DRY RUN (nothing is written)') . " on connection {$name}, master organisation " . \App\Services\Help\HelpGuides::master());
        $this->line("  manifest {$path}: " . count($manifest->guides) . ' guide(s) usable, ' . count($manifest->refused) . ' refused' . ($manifest->commit !== '' ? " (commit {$manifest->commit})" : ''));

        $seeder = new HelpGuideSeeder($manifest, $name);
        $report = $seeder->run($apply);

        $changed = 0;
        $problems = count($report['refused']);

        foreach ($report['refused'] as $label => $why) {
            $this->line("  REFUSED   {$label}: {$why}");
        }

        foreach ($report['guides'] as $guide) {
            $touch = ! ($guide['document'] === 'same' && $guide['entry'] === 'same');
            $changed += ($touch && $guide['problem'] === null) ? 1 : 0;
            $problems += $guide['problem'] !== null ? 1 : 0;

            $this->line(sprintf('  %-9s %s: document %s, placement %s%s%s',
                $guide['problem'] !== null ? 'PROBLEM' : (! $touch ? 'same' : ($apply && $guide['applied'] ? 'WRITTEN' : ($apply ? 'NOT DONE' : 'would')))
                , $guide['slug'], $guide['document'], $guide['entry'],
                $guide['detail'] !== [] ? ' (' . implode(', ', $guide['detail']) . ')' : '',
                $guide['problem'] !== null ? ' - ' . $guide['problem'] : ''));
        }

        foreach ($report['orphans'] as $orphan) {
            $this->line("  NOT IN THE MANIFEST: document {$orphan['document_id']} \"{$orphan['title']}\" is in the library with this command's key. Left alone.");
        }

        $this->line(sprintf('%d guide(s) %s, %d need attention, %d left as they are.', $changed, $apply ? 'written' : 'would be written', $problems, count($report['guides']) - $changed));
        if ($apply && $report['undo'] !== '') {
            $this->line("Undo file: {$report['undo']}  (php artisan help:seed-guides --connection={$name} --rollback=<file> --apply)");
        } elseif (! $apply) {
            $this->line('Nothing was written. Add --apply to write.');
        }

        return $problems > 0 ? self::FAILURE : self::SUCCESS;
    }

    private function undo(string $file, string $name, bool $apply): int
    {
        $this->line('help:seed-guides --rollback - ' . ($apply ? 'APPLY' : 'DRY RUN (nothing is changed)') . " on connection {$name}, from {$file}");

        foreach (HelpGuideSeeder::rollback($file, $apply, $name) as $line) {
            $this->line('  ' . $line);
        }

        if (! $apply) {
            $this->line('Nothing was changed. Add --apply to undo.');
        }

        return self::SUCCESS;
    }
}
