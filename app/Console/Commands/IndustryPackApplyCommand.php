<?php

namespace App\Console\Commands;

use App\Services\IndustryPack\IndustryPackApplier;
use App\Services\IndustryPack\PackBuilder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Copies an industry pack into ONE organisation (the command-line twin of the roster's "Industry pack" action), or takes a run back. A DRY RUN BY DEFAULT.
 *
 *   php artisan industry-pack:apply --tenant=6 --connection=live                                  preview of everything its industry's pack offers: nothing is written
 *   php artisan industry-pack:apply --tenant=6 --connection=live --components=departments,roles   preview of two components
 *   php artisan industry-pack:apply --tenant=6 --connection=live --apply --confirm-live           writes, one transaction per component, and says what it did
 *   php artisan industry-pack:apply --rollback=ip_20261226_ab12cd34 --connection=live             what taking that run back would remove (only what the run created)
 *   php artisan industry-pack:apply --rollback=ip_20261226_ab12cd34 --connection=live --apply --confirm-live
 *
 * Rules: {@see IndustryPackApplier}. Without --connection only the dev host is used; --apply on any other host also needs --confirm-live.
 */
class IndustryPackApplyCommand extends Command
{
    protected $signature = 'industry-pack:apply
        {--tenant= : the organisation (school_setup id)}
        {--industry= : the pack to use; default: the organisation\'s own industry}
        {--components=all : component keys separated by commas, or "all"}
        {--rollback= : the run id to take back (instead of applying)}
        {--apply : write (default: a dry run)}
        {--connection= : the database connection to use; without it only the dev host is allowed}
        {--confirm-live : needed with --apply on any host other than the dev host}';

    protected $description = 'Copy an industry pack into one organisation, or take a run back. Dry run by default.';

    public function handle(): int
    {
        $explicit = $this->option('connection');
        $explicit = is_string($explicit) && $explicit !== '' ? $explicit : null;
        $refusal = ProductMasterIsolateTenantsCommand::refusal($explicit, (string) config('database.default'), (array) config('database.connections'));

        if ($refusal !== null) {
            $this->error($refusal);

            return self::INVALID;
        }

        $name = $explicit ?? (string) config('database.default');
        $config = (array) config('database.connections.' . $name);
        $host = (string) ($config['host'] ?? $name);
        $onDev = in_array((string) ($config['driver'] ?? ''), ['mysql', 'mariadb'], true) ? $host === ProductMasterCheckCommand::DEV_HOST : true;
        $apply = (bool) $this->option('apply');

        if ($apply && ! $onDev && ! $this->option('confirm-live')) {
            $this->error("--apply on host '{$host}' needs --confirm-live (the dev host does not).");

            return self::INVALID;
        }

        $applier = new IndustryPackApplier($name);
        $mode = ($apply ? 'APPLY' : 'DRY RUN') . " on '{$name}' (host {$host})";

        if (is_string($this->option('rollback')) && $this->option('rollback') !== '') {
            $removed = $applier->rollback((string) $this->option('rollback'), ! $apply);
            $this->line($mode . ': ' . ($apply ? 'removed' : 'would remove') . ' by run ' . $this->option('rollback'));

            foreach ($removed as $table => $n) {
                $this->line(sprintf('  %-34s %d', $table, $n));
            }

            return self::SUCCESS;
        }

        $tenant = (string) $this->option('tenant');

        if (! ctype_digit($tenant) || (int) $tenant <= 0) {
            $this->error('--tenant must be an organisation id (a whole number above 0).');

            return self::INVALID;
        }

        $org = DB::connection($name)->table('school_setup')->where('id', (int) $tenant)->first(['id', 'SchoolName', 'institute_type']);

        if (! $org) {
            $this->error("There is no organisation {$tenant} on '{$name}'.");

            return self::FAILURE;
        }

        $industry = PackBuilder::clean(is_string($this->option('industry')) && $this->option('industry') !== '' ? (string) $this->option('industry') : (string) $org->institute_type);
        $pack = $industry !== '' ? $applier->publishedPack($industry) : null;

        if (! $pack) {
            $this->error($industry === '' ? 'This organisation has no industry set: pass --industry.' : "There is no published pack for '{$industry}' on '{$name}'.");

            return self::FAILURE;
        }

        $requested = (string) $this->option('components');

        try {
            $ordered = $applier->order((int) $tenant, $pack, $requested === 'all' ? 'all' : array_map('trim', explode(',', $requested)));
        } catch (\InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::INVALID;
        }

        $this->line($mode . ": organisation {$org->id} {$org->SchoolName}, pack '{$pack->industry}' v{$pack->version}, components " . implode(', ', $ordered));
        $failed = false;

        foreach ($applier->apply((int) $tenant, $pack, $ordered, null, ! $apply) as $r) {
            $this->line(sprintf('  %-13s %-8s created %5d  existing %5d  collisions %3d', $r['component'], $r['status'], $r['created'], $r['existing'], $r['collisions_total']));

            foreach ($r['collisions'] as $c) {
                $this->line("      left alone: {$c['name']} ({$c['reason']})");
            }

            foreach ($r['notes'] as $note) {
                $this->line('      note: ' . $note);
            }

            if ($r['status'] === 'failed') {
                $failed = true;
                $this->error('      failed: ' . $r['error']);
            }
        }

        $this->line($apply ? 'Run ' . ($r['run_id'] ?? '') . ' (take it back with --rollback=<run id>).' : 'Nothing was written.');

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
