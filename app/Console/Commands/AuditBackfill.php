<?php

namespace App\Console\Commands;

use App\Domain\Audit\AuditSchema;
use App\Domain\Audit\Legacy\LegacyBackfill;
use Illuminate\Console\Command;

/**
 * COPY THE OLD AUDIT TRAILS INTO THE CENTRAL LOG'S OWN TABLE. A DRY RUN IS THE DEFAULT AND WRITES NOTHING.
 *
 *   php artisan audit:backfill                        dry run of all three old trails: counts per source, organisation and month, and example sentences
 *   php artisan audit:backfill --source=competency    one trail (competency | performance | onboarding, or the table name)
 *   php artisan audit:backfill --apply                copy the rows that are not copied yet (a second run copies none: 0 new)
 *   php artisan audit:backfill --rollback=bf-20261215-101500   delete exactly that batch from the copy
 *
 * The old tables (`s_competency_activity_log`, `s_performance_activity_log`, `talent_onboarding_activity_log`) are only read. The copy is `g2g_audit_legacy`, NOT `g2g_event`: the
 * Automation engine reacts to new events, and an imported old row there would trigger reactions to something that happened months ago. The audit API lists the copy next to the
 * events (app/Domain/Audit/AuditQuery.php). Rows with no organisation (0 or empty) are skipped and counted: an entry needs an organisation to belong to.
 */
class AuditBackfill extends Command
{
    protected $signature = 'audit:backfill
        {--source=all : competency | performance | onboarding | a table name | all}
        {--apply : really copy (without it nothing is written)}
        {--rollback= : delete the rows of this batch (bf-YYYYMMDD-HHMMSS) from the copy}';

    protected $description = 'Copy the old competency, performance and onboarding audit trails into g2g_audit_legacy (dry run unless --apply)';

    public function handle(): int
    {
        $service = new LegacyBackfill();

        if ((string) $this->option('rollback') !== '') {
            return $this->rollback($service, (string) $this->option('rollback'));
        }

        $tables = LegacyBackfill::tablesFor((string) $this->option('source'));

        if ($tables === []) {
            $this->error('Unknown --source. Use competency, performance, onboarding, a table name or all.');

            return self::FAILURE;
        }

        $apply = (bool) $this->option('apply');
        $batch = LegacyBackfill::newBatchId();

        if ($apply && ! AuditSchema::hasLegacyTable()) {
            $this->error('g2g_audit_legacy does not exist on this database. Run its migration first:');
            $this->line('  php artisan migrate --path=database/migrations/2027_01_15_092000_create_g2g_audit_legacy.php');

            return self::FAILURE;
        }

        $report = $service->run($tables, $apply, $batch);

        $this->line($apply ? "APPLY: copying into g2g_audit_legacy. Batch {$batch}" : 'DRY RUN: nothing is written. (Add --apply to copy.)');

        if (! $apply && ! $report['table_present']) {
            $this->line('Note: g2g_audit_legacy does not exist here yet, so "already there" is 0 in this dry run.');
        }

        $verb = $apply ? 'imported' : 'would import';
        $ok = true;
        $total = ['rows' => 0, 'imported' => 0, 'existing' => 0, 'skipped' => 0];

        foreach ($report['sources'] as $table => $s) {
            $this->line('');
            $this->line(str_repeat('=', 100));

            if (! $s['present']) {
                $this->line("{$table}: this table does not exist on this database. 0 rows.");

                continue;
            }

            $this->line(sprintf(
                '%s (module %s): %d rows; %s %d; already there %d; skipped %d',
                $table,
                config("audit_legacy.sources.{$table}.module"),
                $s['rows'],
                $verb,
                $s['imported'],
                $s['existing'],
                $s['skipped']
            ));
            $this->line(sprintf(
                '  rows whose change the old log cut short (marked in the sentence): %d; exactly %d characters but complete JSON (not marked): %d; done by the system (no person recorded): %d',
                $s['cut'],
                (int) config('audit_legacy.cut_length', 50),
                $s['cut_but_valid'],
                $s['system']
            ));

            foreach ($s['skip_reasons'] as $reason => $count) {
                $this->line("  skipped: {$count} x {$reason}");
            }

            $this->line('  organisation  month      source rows  ' . str_pad($verb, 12) . '  already there  skipped');

            foreach ($s['by'] as $tenant => $months) {
                foreach ($months as $month => $n) {
                    $this->line(sprintf(
                        '  %-12s  %-8s  %11d  %-12d  %13d  %7d',
                        $tenant === 0 ? '0 / none' : (string) $tenant,
                        $month,
                        $n['rows'] ?? 0,
                        $n['imported'] ?? 0,
                        $n['existing'] ?? 0,
                        $n['skipped'] ?? 0
                    ));
                }
            }

            $balanced = $s['rows'] === $s['imported'] + $s['existing'] + $s['skipped'];
            $ok = $ok && $balanced;
            $this->line(sprintf('  reconciliation: %d source rows = %d %s + %d already there + %d skipped: %s', $s['rows'], $s['imported'], $verb, $s['existing'], $s['skipped'], $balanced ? 'OK' : 'DOES NOT ADD UP'));

            if ($s['examples'] !== []) {
                $this->line('  example sentences:');

                foreach ($s['examples'] as $example) {
                    $this->line(sprintf('    [%s] %s  %s', $example['kind'], substr((string) $example['occurred_at'], 0, 19), $example['summary']));
                }
            }

            foreach (array_keys($total) as $key) {
                $total[$key] += $s[$key];
            }
        }

        $this->line('');
        $this->line(sprintf('TOTAL: %d source rows; %s %d; already there %d; skipped %d.', $total['rows'], $verb, $total['imported'], $total['existing'], $total['skipped']));

        if ($apply) {
            $this->line("Batch {$batch} holds {$total['imported']} new rows. To undo exactly this batch: php artisan audit:backfill --rollback={$batch}");
        }

        return $ok ? self::SUCCESS : self::FAILURE;
    }

    private function rollback(LegacyBackfill $service, string $batch): int
    {
        $prefix = preg_quote((string) config('audit_legacy.batch_prefix', 'bf-'), '/');

        if (preg_match('/^' . $prefix . '\d{8}-\d{6}$/', $batch) !== 1) {
            $this->error('That is not a batch id. A batch id looks like ' . config('audit_legacy.batch_prefix', 'bf-') . 'YYYYMMDD-HHMMSS and is printed by --apply.');

            return self::FAILURE;
        }

        if (! AuditSchema::hasLegacyTable()) {
            $this->error('g2g_audit_legacy does not exist on this database: nothing to roll back.');

            return self::FAILURE;
        }

        $counts = $service->batchCounts($batch);
        $deleted = $service->rollback($batch);

        foreach ($counts as $table => $n) {
            $this->line("  {$table}: {$n} rows removed from the copy");
        }

        $this->line("Batch {$batch}: {$deleted} rows deleted from g2g_audit_legacy. The old tables were not touched.");

        return self::SUCCESS;
    }
}
