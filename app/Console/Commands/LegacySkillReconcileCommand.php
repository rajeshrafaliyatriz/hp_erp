<?php

namespace App\Console\Commands;

use App\Services\Competency\LegacySkillReconciler;

/**
 * THE RECONCILIATION R1-R9 of the legacy skill migration (L1, 7 Dec 2026). Read-only: only SELECT is sent. It prints OK, or the offending ROWS BY ID (never a name of a person) for each check.
 *
 *   php artisan legacy-skills:reconcile --tenant=6,7                                   R1-R9 for these organisations
 *   php artisan legacy-skills:reconcile --all --baseline=<M0 file>                     every organisation; R5 and R8 are compared with the file `legacy-skills:report --save` wrote BEFORE the run
 *   php artisan legacy-skills:reconcile --tenant=6 --sql                               print the exact SELECT statements instead of running them (to run by hand through q.php)
 *   exit code 0 when no check failed; 1 when one did ("not started", "not run" and "n/a" are told apart from a pass and do not fail)
 */
class LegacySkillReconcileCommand extends LegacySkillBaseCommand
{
    protected $signature = 'legacy-skills:reconcile
        {--tenant= : Organisation ids, comma separated}
        {--all : Every organisation}
        {--baseline= : An M0 file written by legacy-skills:report --save (R5 and R8 are compared with it; without it, with the audit\'s numbers)}
        {--sql : Print the SELECT statements instead of running them}
        {--connection= : Connection name. Without it only the dev connection is used; any other host must be named here}
        {--json : Print the result as JSON}';

    protected $description = 'Read-only reconciliation R1-R9 of the legacy skill migration: no loss, no leak, nothing legacy changed. Exit 1 when a check fails.';

    public function handle(): int
    {
        return $this->onConnection(fn (string $label): int => $this->reconcile($label));
    }

    private function reconcile(string $connection): int
    {
        $given = $this->option('tenant');
        $named = is_string($given) && trim($given) !== '';
        if (! $named && ! (bool) $this->option('all')) {
            $this->error('Name the organisations with --tenant=6,7, or check all of them with --all.');

            return self::INVALID;
        }
        $tenants = [];
        if ($named) {
            $tenants = $this->tenantIds($given);
            if (is_string($tenants)) {
                $this->error($tenants);

                return self::INVALID;
            }
        }

        if ($this->option('sql')) {
            foreach (LegacySkillReconciler::statements($tenants) as $id => $list) {
                foreach ($list as $sql) {
                    $this->line("-- {$id}\n{$sql};");
                }
            }

            return self::SUCCESS;
        }

        $baseline = null;
        $path = $this->option('baseline');
        if (is_string($path) && $path !== '') {
            $baseline = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
            if (! is_array($baseline) || ($baseline['format'] ?? null) !== 'legacy-skills-m0/1') {
                $this->error("{$path} is not an M0 file written by legacy-skills:report --save. Nothing was checked.");

                return self::INVALID;
            }
        }

        $results = LegacySkillReconciler::run($tenants, $baseline);
        $failed = array_filter($results, fn ($r) => $r['status'] === 'fail');

        if ($this->option('json')) {
            $this->line((string) json_encode(['connection' => $connection, 'tenants' => $tenants, 'results' => $results], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

            return $failed === [] ? self::SUCCESS : self::FAILURE;
        }

        $this->line('legacy-skills:reconcile (read-only) - connection ' . $connection . ' - ' . ($tenants === [] ? 'every organisation' : 'organisation ' . implode(', ', $tenants)));
        $labels = ['ok' => 'OK     ', 'fail' => 'FAIL   ', 'not_started' => 'NOT YET', 'not_run' => 'NOT RUN', 'n/a' => 'N/A    '];
        foreach ($results as $r) {
            $this->line("{$r['id']} {$labels[$r['status']]} {$r['title']}");
            foreach ($r['lines'] as $line) {
                $this->line('           ' . $line);
            }
        }
        $this->line('');
        $this->line($failed === []
            ? 'RESULT: no check failed' . (count(array_filter($results, fn ($r) => $r['status'] !== 'ok')) > 0 ? ' (the ones that are not OK have not started, did not run or do not apply: read them above).' : '.')
            : 'RESULT: ' . count($failed) . ' check(s) FAILED: ' . implode(', ', array_column($failed, 'id')) . '. Do not go on until they are understood.');

        return $failed === [] ? self::SUCCESS : self::FAILURE;
    }
}
