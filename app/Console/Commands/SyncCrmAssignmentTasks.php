<?php

namespace App\Console\Commands;

use App\Services\TaskManagement\CrmMirror\CrmAssignmentMirror;
use App\Services\TaskManagement\LinkedTaskService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

/**
 * Give every CRM record that is assigned to a person a task for that person (Docs/task-integration/CONTRACT.md C3). Safety net and backfill for the immediate path
 * (App\Http\Middleware\MirrorCrmAssignments): it also catches the writes that are not HTTP requests (imports, round-robin, workflows, ICS import, recurrence).
 *
 * DRY RUN BY DEFAULT. Without --apply it prints what it WOULD do, per record type and per person, and the largest single-person load, and writes nothing. With --apply it writes, one
 * database transaction per organisation, and a second run changes nothing (the mirror is idempotent).
 *
 * THE WINDOW. The scheduled run uses `--apply --since="-1 day"`: only records changed in the last day. `--all` ignores the window and covers every record that is already
 * assigned: that is the backfill that would put about 100 leads on one person on dev, so it is a deliberate step taken on the owner's word, never a default and never scheduled.
 *
 * It sends nothing: no email, SMS, webhook or notification (LinkedTaskService inserts the task directly). With TASK_LINKS_ENABLED off it exits quietly.
 */
class SyncCrmAssignmentTasks extends Command
{
    protected $signature = 'tasks:sync-crm-assignments
        {--tenant= : one organisation id (default every organisation that has an assigned record)}
        {--since=-1 day : only records changed since this time, any text strtotime reads}
        {--all : ignore --since and cover every assigned record (the full backfill)}
        {--types= : comma-separated record types (default all, see config/task_link_sources.php)}
        {--apply : write the tasks (without it nothing is written)}
        {--limit=5000 : most records examined per type and organisation}';

    protected $description = 'Give every CRM record assigned to a person a task for that person (dry run unless --apply)';

    public function handle(CrmAssignmentMirror $mirror): int
    {
        if (! LinkedTaskService::enabled()) {
            if ($this->output->isVerbose()) {
                $this->line(CrmAssignmentMirror::NOTE_OFF);
            }

            return self::SUCCESS;
        }

        $apply = (bool) $this->option('apply');
        $limit = max(1, (int) $this->option('limit'));
        $types = null;
        if (trim((string) $this->option('types')) !== '') {
            $types = array_values(array_filter(array_map('trim', explode(',', (string) $this->option('types')))));
        }

        $since = null;
        if (! $this->option('all')) {
            $text = trim((string) $this->option('since'));
            try {
                $since = Carbon::parse($text === '' ? '-1 day' : $text);
            } catch (Throwable) {
                $this->error("--since '{$text}' is not a time I can read. Try \"-1 day\" or \"2026-12-01 09:00\".");

                return self::INVALID;
            }
        }

        try {
            if ($this->option('tenant') !== null && $this->option('tenant') !== '') {
                if (! ctype_digit((string) $this->option('tenant')) || (int) $this->option('tenant') < 1) {
                    $this->error('--tenant must be an organisation id.');

                    return self::INVALID;
                }
                $tenants = [(int) $this->option('tenant')];
            } else {
                $tenants = $mirror->tenantsWithWork($since, $types);
            }
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::INVALID;
        }

        $this->line($apply ? 'CRM assignment mirror: APPLIED (tasks were written)' : 'CRM assignment mirror: DRY RUN (nothing was written; add --apply to write)');
        $this->line($since ? 'Window: records changed since ' . $since->format('Y-m-d H:i:s') . ' (add --all to cover every assigned record)' : 'Window: none (--all: every assigned record)');

        $failed = false;
        $loads = [];
        $totals = ['created' => 0, 'updated' => 0, 'unchanged' => 0, 'skipped' => 0] + CrmAssignmentMirror::emptyCounters() + ['skipped_no_academic_year' => 0];

        foreach ($tenants as $tenant) {
            try {
                $result = $apply
                    ? DB::transaction(fn () => $mirror->run($tenant, null, $since, $types, true, $limit))
                    : $mirror->run($tenant, null, $since, $types, false, $limit);
            } catch (InvalidArgumentException $e) {
                $this->error($e->getMessage());

                return self::INVALID;
            } catch (Throwable $e) {
                // The class and the message of the failure, never a token or a row: this goes to a log file on a schedule.
                $this->error("Organisation {$tenant}: failed and rolled back (" . class_basename($e) . ': ' . $e->getMessage() . ')');
                $failed = true;

                continue;
            }

            $this->line('');
            $this->line("Organisation {$tenant}" . ($result['syear'] !== null ? " (school year {$result['syear']})" : ''));
            foreach ($result['notes'] as $note) {
                $this->warn('  ' . $note);
            }
            // A school year is never guessed, so a tenant without one gets nothing: say how many assigned records that left undone, in the one place a person will read it.
            if ($result['skipped_no_academic_year'] > 0) {
                $this->warn(sprintf('  Skipped: %s x%d', CrmAssignmentMirror::SKIP_NO_YEAR, $result['skipped_no_academic_year']));
                $totals['skipped_no_academic_year'] += $result['skipped_no_academic_year'];
            }

            $rows = [];
            $reasons = [];
            foreach ($result['types'] as $type => $counts) {
                $skipped = array_sum($counts['skipped']);
                if ($counts['examined'] === 0 && $skipped === 0 && array_sum(array_intersect_key($counts, array_flip(CrmAssignmentMirror::COUNTERS))) === 0) {
                    continue;
                }
                $rows[] = [$type, $counts['created'], $counts['updated'], $counts['unchanged'], $skipped, $counts['examined'] . ($counts['truncated'] ? '+' : '')];
                foreach ($counts['skipped'] as $reason => $n) {
                    $reasons[] = "  {$type}: {$reason} x{$n}";
                }
                foreach (['created', 'updated', 'unchanged', ...CrmAssignmentMirror::COUNTERS] as $key) {
                    $totals[$key] += $counts[$key];
                }
                $totals['skipped'] += $skipped;
                if ($counts['truncated']) {
                    $reasons[] = "  {$type}: stopped at the limit of {$limit} records; raise --limit to see the rest";
                }
            }

            if ($rows === []) {
                $this->line('  Nothing assigned to look at.');
            } else {
                $this->table(['Type', $apply ? 'Created' : 'Would create', $apply ? 'Updated' : 'Would update', 'Unchanged', 'Skipped', 'Examined'], $rows);
            }
            if ($reasons !== []) {
                $this->line('Skipped, and why:');
                foreach ($reasons as $reason) {
                    $this->line($reason);
                }
            }

            foreach ($result['load'] as $user => $n) {
                $loads[$user] = ($loads[$user] ?? 0) + $n;
            }
        }

        arsort($loads);
        $this->line('');
        $this->line(sprintf('Total: %d %s, %d %s, %d unchanged, %d skipped.', $totals['created'], $apply ? 'created' : 'would be created', $totals['updated'], $apply ? 'updated' : 'would be updated', $totals['unchanged'], $totals['skipped']));
        // The numbers an owner asks about before saying "go": the standing customer responsibilities, the tasks whose record is gone, the events the date window brought in, the
        // assigned records a tenant without a school year got nothing for. Always printed, so a zero is something he can see and a dry run and an apply have the same shape.
        $will = $apply ? '' : 'would be ';
        $this->line(sprintf(
            'Ongoing responsibilities: %d %screated, %d %smoved to a new owner, %d %sended (nobody owns the organization), %d %sreopened, %d old org_account link(s) %sre-pointed.',
            $totals['ongoing_created'], $will, $totals['ongoing_moved'], $will, $totals['ongoing_ended'], $will, $totals['ongoing_reopened'], $will, $totals['ongoing_repointed'], $will,
        ));
        $this->line(sprintf('Records gone: %d open task(s) %sended because their record was deleted or the event cancelled (ended_record_gone).', $totals['ended_record_gone'], $will));
        $this->line(sprintf('Events brought in by the next-%d-days window: %d (event_window).', (int) config('task_link_sources.calendar_event.create_window.days', 7), $totals['event_window']));
        $this->line(sprintf('Skipped, no academic year for this organisation: %d (skipped_no_academic_year).', $totals['skipped_no_academic_year']));
        if ($loads !== []) {
            $this->line($apply ? 'Tasks created, per person (largest first):' : 'Tasks that would be created, per person (largest first):');
            foreach (array_slice($loads, 0, 10, true) as $user => $n) {
                $this->line("  user {$user}: {$n}");
            }
            $top = array_key_first($loads);
            $this->line("Largest single-person load: user {$top}, {$loads[$top]} task(s).");
        } else {
            $this->line('Largest single-person load: none.');
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
