<?php

namespace App\Console\Commands;

use App\Domain\Process\Legacy\LegacyMigrator;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Move the old Add process into the one process model, without loss (Docs/platform-services/process-builder/CONTRACT.md section 7). What it does and never does is on
 * App\Domain\Process\Legacy\LegacyMigrator; this is the way an operator drives it.
 *
 *   php artisan process:migrate-legacy                      DRY RUN (the default): reads, decides, writes nothing, and says what it would do
 *   php artisan process:migrate-legacy --apply              writes it, one transaction per organisation
 *   php artisan process:migrate-legacy --rollback           removes exactly what --apply made
 *   --tenant=6                                              only that organisation
 *   --report=D:\path\parity.json                            where the parity report goes (default: storage/app/process-migration/)
 *   --database=live                                         run against another connection of config/database.php
 *
 * The report is written in every mode, a dry run included: it is the thing a dry run is for. It lists, per organisation, each old process with what it becomes, the numbers
 * that must match (old steps and tasks against new steps and tracked tasks), the tasks of deleted old processes (reported, never touched) and the tasks stamped with a school
 * year the organisation does not run (reported, never restamped).
 *
 * A second run of --apply adds nothing. A failure in one organisation rolls back that organisation only and is named in the report; the exit status is then non-zero.
 */
class ProcessMigrateLegacy extends Command
{
    protected $signature = 'process:migrate-legacy
                            {--tenant= : Only this organisation (its id)}
                            {--apply : Write the migration. Without this the command only reports what it would do}
                            {--rollback : Remove what the migration made: the rows that carry a legacy_ref, their children, and the links it made}
                            {--report= : Where to write the parity report (JSON). Default: storage/app/process-migration/}
                            {--database= : The connection to run against. Default: the application\'s own}';

    protected $description = 'Move the old Add process (and the tasks of native process runs) into the Process builder without loss. Dry run unless --apply; --rollback undoes it.';

    public function handle(LegacyMigrator $migrator): int
    {
        if ($this->option('apply') && $this->option('rollback')) {
            $this->error('Choose --apply or --rollback, not both.');

            return self::INVALID;
        }
        $tenant = $this->option('tenant');
        if ($tenant !== null && (! ctype_digit((string) $tenant) || (int) $tenant < 1)) {
            $this->error('--tenant must be an organisation id.');

            return self::INVALID;
        }

        $previous = DB::getDefaultConnection();
        if (($database = $this->option('database')) !== null) {
            if (config("database.connections.{$database}") === null) {
                $this->error("There is no database connection called \"{$database}\".");

                return self::INVALID;
            }
            DB::setDefaultConnection($database);
        }

        try {
            return $this->run_($migrator, $tenant === null ? null : (int) $tenant);
        } finally {
            DB::setDefaultConnection($previous);
        }
    }

    private function run_(LegacyMigrator $migrator, ?int $only): int
    {
        if (($problem = $migrator->notReady()) !== null) {
            $this->error($problem);

            return self::FAILURE;
        }

        $mode = $this->option('rollback') ? 'rollback' : ($this->option('apply') ? 'apply' : 'dry-run');
        $report = [
            'command' => 'process:migrate-legacy', 'mode' => $mode, 'generated_at' => now()->toIso8601String(), 'database' => DB::getDefaultConnection(),
            'tenant_filter' => $only, 'tenants' => [], 'totals' => [],
        ];
        $failed = false;

        foreach ($migrator->tenants($only) as $tenant) {
            try {
                $entry = $mode === 'rollback' ? ['tenant' => $tenant, 'removed' => $migrator->rollback($tenant), 'error' => null] : $this->migrate($migrator, $tenant, $mode === 'apply');
            } catch (Throwable $e) {
                report($e);
                $failed = true;
                $entry = ['tenant' => $tenant, 'error' => $e->getMessage(), 'note' => $mode === 'rollback' ? 'Nothing of this organisation was removed.' : 'This organisation was rolled back as a whole: nothing of it was written.'];
                $this->error("Organisation {$tenant}: " . $e->getMessage());
            }
            $report['tenants'][] = $entry;
        }

        $report['totals'] = $this->totals($report['tenants'], $mode);
        $path = $this->write($report, $mode);

        $this->summarise($report, $path);

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    /** @return array<string, mixed> */
    private function migrate(LegacyMigrator $migrator, int $tenant, bool $apply): array
    {
        $plan = $migrator->plan($tenant);
        $written = $apply ? $migrator->apply($tenant, $plan) : null;

        return [
            'tenant' => $tenant,
            'processes' => array_map(fn (array $p) => [
                'legacy_ref' => $p['legacy_ref'], 'name' => $p['name'], 'old_status' => $p['old_status'],
                'action' => $p['exists'] ? 'already migrated' : ($apply ? 'created' : 'would create'),
                'becomes' => ['status' => $p['process']['status'], 'scope_type' => $p['process']['scope_type'], 'module_key' => $p['process']['module_key']],
                'steps' => array_map(fn (array $s) => ['type' => $s['step_type'], 'title' => $s['title'], 'assignee' => $s['assignee_value'], 'legacy_actor' => $s['config']['legacy_actor'] ?? null], $p['steps']),
                'version_1' => $p['version'],
                'run' => $p['run'] === null ? null : ['status' => $p['run']['row']['status'], 'steps' => array_map(fn (array $s) => ['title' => $s['title'], 'status' => $s['status'], 'task_id' => $s['task_id']], $p['run']['steps'])],
                'parity' => $p['parity'], 'issues' => $p['issues'],
            ], $plan['processes']),
            'native_links' => $plan['s2_links'],
            'orphans_reported_not_touched' => $plan['orphans'],
            'school_year_mismatch_reported_not_restamped' => $plan['syear_mismatch'],
            'written' => $written,
            'error' => null,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $tenants
     * @return array<string, mixed>
     */
    private function totals(array $tenants, string $mode): array
    {
        $t = ['organisations' => count($tenants), 'processes' => 0, 'already_migrated' => 0, 'native_links' => 0, 'orphan_tasks' => 0, 'school_year_mismatches' => 0, 'parity_mismatches' => 0, 'errors' => 0];

        foreach ($tenants as $entry) {
            if (($entry['error'] ?? null) !== null) {
                $t['errors']++;

                continue;
            }
            if ($mode === 'rollback') {
                foreach ($entry['removed'] as $name => $n) {
                    $t['removed_' . $name] = ($t['removed_' . $name] ?? 0) + $n;
                }

                continue;
            }
            foreach ($entry['processes'] as $p) {
                $p['action'] === 'already migrated' ? $t['already_migrated']++ : $t['processes']++;
                $t['parity_mismatches'] += $p['parity']['match'] ? 0 : 1;
            }
            $t['native_links'] += count($entry['native_links']);
            $t['orphan_tasks'] += count($entry['orphans_reported_not_touched']);
            $t['school_year_mismatches'] += count($entry['school_year_mismatch_reported_not_restamped']);
            foreach ((array) $entry['written'] as $name => $n) {
                $t['written_' . $name] = ($t['written_' . $name] ?? 0) + $n;
            }
        }

        return $t;
    }

    /** @param  array<string, mixed>  $report */
    private function write(array $report, string $mode): string
    {
        $path = (string) ($this->option('report') ?: storage_path('app/process-migration/legacy-parity-' . $mode . '-' . now()->format('Ymd-His') . '.json'));
        $dir = dirname($path);
        if (! is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        file_put_contents($path, json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        return $path;
    }

    /** @param  array<string, mixed>  $report */
    private function summarise(array $report, string $path): void
    {
        $label = ['dry-run' => 'DRY RUN: nothing was written', 'apply' => 'APPLIED', 'rollback' => 'ROLLED BACK'][$report['mode']];
        $this->line($label . ' (database: ' . $report['database'] . ')');

        foreach ($report['totals'] as $name => $n) {
            $this->line(sprintf('  %-28s %s', str_replace('_', ' ', $name), $n));
        }
        $this->line('Parity report: ' . $path);
    }
}
