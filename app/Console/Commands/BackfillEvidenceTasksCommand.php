<?php

namespace App\Console\Commands;

use App\Services\Competency\EvidenceBackfill;

/**
 * Evidence for tasks that were completed and approved BEFORE tasks could be linked to competencies (Track EV-C, S9; spec: tracks/2026-12-05/AB-evidence/EVIDENCE-ARCHITECTURE.md section 3.3 point 7).
 *
 *   php artisan tasks:backfill-evidence --tenant=6                                DRY RUN: the approval events on file (live: 131 `task.approved`), how many belong to a task that is
 *                                                                                 linked to a competency (0 until links exist), what each linked task would write, and how many
 *                                                                                 completed tasks would be reached by copying their duty's competencies
 *   php artisan tasks:backfill-evidence --tenant=6 --apply                        brings the evidence of every LINKED task in line with what the task is (recorded, verified, withdrawn)
 *   php artisan tasks:backfill-evidence --tenant=6 --apply --link-from-duty       first copies the duty's competencies onto the completed tasks that have a duty (origin `duty`, no level)
 *   php artisan tasks:backfill-evidence --rollback=<summary.json>                 undoes one run
 *
 * The person credited is the one the task was ASSIGNED TO; only an approval event by somebody else verifies (the approved_by stamp the old screen leaves with no event is never read); a
 * task with no link writes nothing. NEVER a level: this command never calls the rating writer, whatever the organisation's `task_moves_level` says. The duty copy is the only thing that
 * adds links and it is off unless asked for.
 */
class BackfillEvidenceTasksCommand extends BackfillEvidenceBase
{
    protected $signature = 'tasks:backfill-evidence ' . self::COMMON . '
        {--link-from-duty : With --apply: first copy the duty\'s competencies onto the completed tasks that have a duty}';

    protected $description = 'Dry run by default: record the competency evidence of linked tasks that were completed or approved before the common evidence path (evidence rows only, never a level).';

    protected function kind(): string
    {
        return 'tasks';
    }

    protected function sources(): array
    {
        return ['task'];
    }

    protected function tenantsToLookAt(EvidenceBackfill $backfill): array
    {
        return $backfill->taskTenants();
    }

    protected function plan(EvidenceBackfill $backfill, int $tenant): array
    {
        return $backfill->taskPlan($tenant);
    }

    protected function carryOut(EvidenceBackfill $backfill, int $tenant, array $plan): array
    {
        return $backfill->taskApply($tenant, (bool) $this->option('link-from-duty'));
    }

    protected function report(array $plan, bool $apply): void
    {
        $this->line("organisation {$plan['tenant']}");

        if (! $plan['links_ready'] || ! $plan['evidence_ready']) {
            $this->warn('  ' . (! $plan['links_ready'] ? 'there is no `task_competency_link` table' : 'the evidence table has no `verification` column') . ' here: the EV-A migrations 091500 and 091900 have not run on this database. The counts below are the events only.');
        }

        $e = $plan['events'];
        $this->line(sprintf('  events on file: %d task.approved (%d tasks), %d task.rejected (%d tasks), %d task.reopened (%d tasks)', $e['task.approved']['events'], $e['task.approved']['tasks'], $e['task.rejected']['events'], $e['task.rejected']['tasks'], $e['task.reopened']['events'], $e['task.reopened']['tasks']));
        $this->line(sprintf('  the newest event of each task: %d approved, %d sent back, %d reopened', $plan['latest']['approved'], $plan['latest']['sent_back'], $plan['latest']['reopened']));

        $a = $plan['approved'];
        $this->line(sprintf('  of the %d approved tasks: %d found here (%d missing or deleted), %d with an assignee on record (%d approved by another person, %d by the assignee)', $a['tasks'], $a['task_found'], $a['task_missing'], $a['assignee_found'], $a['by_another_person'], $a['by_the_assignee']));
        $this->line(sprintf('  linked to a competency: %d (%d link rows); not linked: %d - those write nothing until somebody links them', $a['linked'], $a['link_rows'], $a['unlinked']));

        $l = $plan['linked_tasks'];
        $verb = $apply ? 'writing' : 'would write';
        $this->line(sprintf('  linked tasks: %d; evidence rows %s: %d new, %d changed, %d already right (%d verified, %d recorded); %d not completed, %d cannot be credited (nobody assigned)', $l['tasks'], $verb, $l['rows_to_create'], $l['rows_to_change'], $l['rows_unchanged'], $l['verified'], $l['recorded'], $l['not_completed'], $l['cannot_credit']));

        $d = $plan['duty'];
        $this->line(sprintf('  completed tasks with a duty: %d; reached by the duty\'s competency mapping: %d (read as the task screens read it); if the same id were a catalogue task id: %d - add --link-from-duty to copy them', $d['completed_with_duty'], $d['reach_by_duty'], $d['reach_if_id_were_a_catalogue_id']));
        $this->line('  the rule that lets verified tasks move a level is ' . ($plan['rule_on'] ? 'ON for this organisation, and this command still writes NO level' : 'off, and this command writes no level either way'));
    }
}
