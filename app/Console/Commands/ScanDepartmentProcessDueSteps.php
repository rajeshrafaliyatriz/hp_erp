<?php

namespace App\Console\Commands;

use App\Domain\Process\Engine\ProcessRunEngine;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Auto-complete a `wait_delay` step once its due_at has elapsed, and record
 * `process.step.due_soon` for an in-progress task/approval step closing in
 * on its own due_at.
 *
 * Shaped like ScanCertificationExpiry on purpose: a daily/periodic scan over
 * current state rather than a timer per run (a queued delayed job per
 * wait_delay step would work too, but would mean one scheduled job in the
 * queue per in-flight step across every tenant - a table scan here is
 * cheaper and, being idempotent on `status`, catches up fine after a missed
 * cycle the same way the certification sweep does).
 *
 * Delegates the actual advancement to ProcessRunEngine::completeWaitStep()
 * rather than duplicating the engine's step-activation/cascade logic here - a
 * run only ever executes its published snapshot.
 *
 * After the clock work it runs the engine's `reconcile`: the safety net that
 * puts a step and its task back in agreement when a writer that never told the
 * engine changed one of them (the task side tells the engine in the request
 * itself; this only catches what that missed, and only where this command runs).
 */
class ScanDepartmentProcessDueSteps extends Command
{
    protected $signature = 'process-runs:scan-due
                            {--limit=500 : Maximum run-steps examined per run}
                            {--report-only : Only report where a step and its task disagree; change nothing there}';

    protected $description = 'Auto-complete elapsed wait_delay steps, flag soon-due steps and put steps and their tasks back in agreement across in-flight process runs.';

    public function __construct(private readonly ProcessRunEngine $engine)
    {
        parent::__construct();
    }

    public function handle(): int
    {
        $limit = max(1, (int) $this->option('limit'));

        $elapsedWaits = DB::table('department_process_run_steps as rs')
            ->join('department_process_runs as r', 'r.id', '=', 'rs.run_id')
            ->where('r.status', 'running')
            ->where('rs.step_type_snapshot', 'wait_delay')
            ->where('rs.status', 'in_progress')
            ->whereNotNull('rs.due_at')
            ->where('rs.due_at', '<=', now())
            ->limit($limit)
            ->get(['rs.id', 'rs.run_id', 'rs.step_node_key']);

        $completed = 0;
        foreach ($elapsedWaits as $row) {
            if ($this->engine->completeWaitStep((int) $row->run_id, $row->step_node_key)) {
                $completed++;
            }
        }

        $flagged = $this->flagDueSoon($limit);

        $this->info(sprintf(
            'Scanned: %d elapsed wait step(s) found, %d completed. %d step(s) flagged due soon.',
            $elapsedWaits->count(), $completed, $flagged
        ));

        $report = $this->engine->reconcile(null, $limit, ! $this->option('report-only'));
        $this->info(sprintf(
            'Reconciled: %d step(s) examined, %d where a step and its task disagreed, %d put right%s.',
            $report['examined'], $report['drift'], $report['fixed'], $report['applied'] ? '' : ' (report only)'
        ));

        return self::SUCCESS;
    }

    /**
     * One `process.step.due_soon` event per step crossing into its last 24
     * hours - at most once per step, guarded by checking for a prior
     * emission rather than a unique-key retry (department_process_run_events
     * carries no idempotency column, unlike g2g_event). This command finds the
     * steps; the engine writes the line, so it carries the same facts (process,
     * run, step) as every other line the engine writes.
     */
    private function flagDueSoon(int $limit): int
    {
        $soon = now()->addHours(24);

        $candidates = DB::table('department_process_run_steps as rs')
            ->join('department_process_runs as r', 'r.id', '=', 'rs.run_id')
            ->where('r.status', 'running')
            ->where('rs.status', 'in_progress')
            ->whereIn('rs.step_type_snapshot', ['task', 'approval', 'milestone', 'decision'])
            ->whereNotNull('rs.due_at')
            ->where('rs.due_at', '<=', $soon)
            ->where('rs.due_at', '>', now())
            ->limit($limit)
            ->get(['rs.id', 'rs.due_at']);

        $flagged = 0;
        foreach ($candidates as $row) {
            if ($this->engine->flagDueSoon((int) $row->id, (string) $row->due_at)) {
                $flagged++;
            }
        }

        return $flagged;
    }
}
