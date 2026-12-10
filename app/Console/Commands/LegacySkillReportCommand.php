<?php

namespace App\Console\Commands;

use App\Services\Competency\LegacySkillMap;
use App\Services\Competency\LegacySkillReconciler;
use App\Services\Competency\LegacySkillReport;
use Illuminate\Support\Facades\DB;

/**
 * STEP M0 of the legacy skill migration: THE PREFLIGHT REPORT (L1, 7 Dec 2026). Read-only: only SELECT is sent.
 *
 *   php artisan legacy-skills:report                           the columns the migration reads (missing ones named), whether the two new tables are there, the counts per organisation, and the
 *                                                             audit's baselines (R5 the engine's requirements, R6 the old matrix rows, R8 the checksum of the old role-skill table)
 *   php artisan legacy-skills:report --compare=live            also: how the tables of the two databases differ and which migrations only one of them has run (live has missed migrations before)
 *   php artisan legacy-skills:report --save                    also: save the counts as an M0 file; `legacy-skills:reconcile --baseline=<file>` compares with it (R5, R8)
 *   --tenant=6,7  --connection=<name>  --image-dir=<dir>  --json
 */
class LegacySkillReportCommand extends LegacySkillBaseCommand
{
    protected $signature = 'legacy-skills:report
        {--tenant= : Only these organisations in the per-organisation table (comma separated)}
        {--compare= : Another connection to compare the tables and the migrations with (read-only)}
        {--save : Save the counts as an M0 file for the reconciliation}
        {--connection= : Connection name. Without it only the dev connection is used; any other host must be named here}
        {--image-dir= : Directory for the M0 file (default Docs/capability-intelligence/_evidence/legacy-skills)}
        {--json : Print the counts as JSON}';

    protected $description = 'Read-only preflight (M0) of the legacy skill migration: columns, new tables, counts per organisation, the audit\'s baselines, and an optional comparison of two databases.';

    public function handle(): int
    {
        return $this->onConnection(fn (string $label): int => $this->report($label));
    }

    private function report(string $connection): int
    {
        $tenants = [];
        if (is_string($this->option('tenant')) && trim((string) $this->option('tenant')) !== '') {
            $tenants = $this->tenantIds($this->option('tenant'));
            if (is_string($tenants)) {
                $this->error($tenants);

                return self::INVALID;
            }
        }
        $compare = $this->option('compare');
        $compare = is_string($compare) && $compare !== '' ? $compare : null;
        if ($compare !== null && ! is_array(config('database.connections.' . $compare))) {
            $this->error("There is no database connection named '{$compare}'.");

            return self::INVALID;
        }

        $snapshot = LegacySkillReconciler::snapshot($connection);
        if ($this->option('json')) {
            $this->line((string) json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

            return self::SUCCESS;
        }

        $this->line('legacy-skills:report (M0, read-only) - connection ' . $connection);

        $missing = LegacySkillReport::missing($connection);
        if ($missing === []) {
            $this->line('Columns the migration reads: all there.');
        } else {
            $this->line('Columns the migration reads: MISSING ' . implode('; ', array_map(fn ($t, $c) => $t . ' ' . implode(', ', $c), array_keys($missing), $missing)));
        }
        $this->line(LegacySkillMap::available()
            ? 'The two new tables (legacy_skill_map, role_skill_reference): there.'
            : 'The two new tables (legacy_skill_map, role_skill_reference): not on this connection yet (migration ' . LegacySkillMap::MIGRATION . ').');

        $this->line('');
        $this->line('Per organisation:');
        $all = array_unique(array_merge(array_keys($snapshot['alive_skills']), array_keys($snapshot['role_skill']), array_keys($snapshot['engine'])));
        sort($all);
        foreach ($all as $tenant) {
            if ($tenants !== [] && ! in_array($tenant, $tenants, true)) {
                continue;
            }
            $this->line(sprintf(
                '  organisation %-4d alive skills %-6s old role-skill rows %-7s engine requirements %s',
                $tenant, number_format($snapshot['alive_skills'][$tenant] ?? 0), number_format($snapshot['role_skill'][$tenant] ?? 0), number_format($snapshot['engine'][$tenant] ?? 0)
            ));
        }

        $this->line('');
        $this->line('The audit\'s baselines (7 Dec 2026):');
        foreach (LegacySkillReconciler::BASELINE_ENGINE as $tenant => $want) {
            $have = $snapshot['engine'][$tenant] ?? 0;
            $this->line("  R5 organisation {$tenant}: {$have} engine requirements (baseline {$want})" . ($have === $want ? '' : '   DIFFERENT'));
        }
        $this->line('  R6 old matrix rows with an organisation, a person and a level: ' . ($snapshot['matrix_real'] ?? 'table not here') . ' (baseline ' . LegacySkillReconciler::BASELINE_MATRIX . ')');
        $role = $snapshot['legacy']['s_user_skill_jobrole'] ?? null;
        $want = LegacySkillReconciler::BASELINE_ROLE_SKILL;
        $this->line($role === null ? '  R8 s_user_skill_jobrole: table not here' : "  R8 s_user_skill_jobrole: {$role['rows']} rows, checksum {$role['checksum']} (baseline {$want['rows']} rows, checksum {$want['checksum']})"
            . ($role['rows'] === $want['rows'] && $role['checksum'] === $want['checksum'] ? '' : '   DIFFERENT'));

        if ($compare !== null) {
            $this->line('');
            $this->line("Compared with {$compare} (read-only):");
            $columns = LegacySkillReport::columnDifferences($connection, $compare);
            $this->line($columns === [] ? '  tables and columns: identical' : '  tables and columns that differ:');
            foreach ($columns as $line) {
                $this->line('    ' . $line);
            }
            try {
                [$onlyHere, $onlyThere] = LegacySkillReport::migrationDifferences($connection, $compare);
                foreach ([[$connection, $onlyHere], [$compare, $onlyThere]] as [$name, $list]) {
                    $this->line($list === [] ? "  migrations only on {$name}: none" : "  migrations only on {$name}: " . count($list));
                    foreach (array_slice($list, 0, 30) as $migration) {
                        $this->line('    ' . $migration);
                    }
                    if (count($list) > 30) {
                        $this->line('    ... and ' . (count($list) - 30) . ' more');
                    }
                }
            } catch (\Throwable $e) {
                $this->line('  the migrations tables could not be compared: ' . $e->getMessage());
            }
        }

        if ($this->option('save')) {
            $path = $this->folder() . '/legacy-skills-m0-' . now()->format('Ymd-His') . '-' . substr(bin2hex(random_bytes(2)), 0, 4) . '.json';
            $this->line('');
            $this->line($this->save($path, $snapshot) ? "M0 file saved to {$path} (compare later with: php artisan legacy-skills:reconcile --tenant=... --baseline={$path})" : "The M0 file could not be saved to {$path}.");
        }

        return self::SUCCESS;
    }
}
