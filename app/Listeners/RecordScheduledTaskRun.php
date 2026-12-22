<?php

namespace App\Listeners;

use App\Services\Platform\SchedulerGuards;
use Illuminate\Console\Events\ScheduledBackgroundTaskFinished;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Events\ScheduledTaskSkipped;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Writes `g2g_platform_task_runs`: THE ONLY WRITER OF A SCHEDULED RUN, one row per run (S1 / SCH, 7 Dec 2026).
 *
 * ═══════════════════════════════════════════════════════════════════════════
 * WHY ONE LISTENER AND NOT SIX `->onSuccess()` CALLS
 * ═══════════════════════════════════════════════════════════════════════════
 *
 * The obvious way to record runs is to chain `->onSuccess(...)->onFailure(...)` onto each entry in `routes/console.php`. That is six edits, and - more to the point - it is six
 * edits that must be remembered for the SEVENTH task somebody adds next year. The failure is silent: the new task simply never appears to have run, and the console reports it as
 * unknown forever. Laravel already emits `ScheduledTaskStarting`, `ScheduledTaskFinished`, `ScheduledTaskFailed`, `ScheduledTaskSkipped` and, for a background job,
 * `ScheduledBackgroundTaskFinished` for every scheduled task. Listening once covers everything registered now and everything registered later.
 *
 * ── A BACKGROUND JOB IS NOT FINISHED WHEN IT IS LAUNCHED ────────────────────
 *
 * For a `runInBackground()` entry the framework dispatches `ScheduledTaskFinished` as soon as it has started the detached shell (the "runtime" is the launch, a few milliseconds),
 * and the real outcome arrives later, in ANOTHER PHP process, when the shell calls `schedule:finish`, which dispatches `ScheduledBackgroundTaskFinished` with the real exit code.
 * This class used to close the row at launch as `ok` (whatever the job then did) and never listened for the real end. Now: a launched background run stays OPEN, and the real end
 * closes it with its real exit code. Because the two events arrive in different processes, nothing is remembered in memory: the open row is found again by (task, no status yet).
 *
 * ── A RUN THAT NEVER REPORTS ────────────────────────────────────────────────
 *
 * Every entry carries `withoutOverlapping(N)`, so a second run of the same task cannot start while the first is alive; when its lock has expired the first is dead. So when a task
 * STARTS and an older row of the same task is still open, that run never reported (the shell was killed, or `schedule:finish` did not complete): it is closed as `failed` with that
 * said, which keeps "at most one open row per task" true and lets the reliability detector tell a hung job from an old one.
 *
 * ── SKIPPED IS RECORDED, AND IT MATTERS ─────────────────────────────────────
 *
 * `withoutOverlapping()` skips a task whose previous run is still going. A task that is skipped every time is a task that is permanently stuck, and without this event it looks
 * identical to one that is simply not due. That is exactly the shape of failure this whole console exists to surface. A skip has TWO different meanings and the row says which:
 *   - an overlap: one row per skip (a job skipped again and again is the finding);
 *   - a HOLD or a GUARD (`SCHEDULER_HOLD`, a missing table): the reason, and consecutive identical ones are ONE row whose `finished_at` is the last time it was seen, so a job that
 *     is held for a month is one row, not 43,000, and is not mistaken for a stuck job.
 *
 * ── IT NEVER THROWS ─────────────────────────────────────────────────────────
 *
 * Every method swallows its own failures. This is instrumentation: a ledger that can break the job it is documenting is worse than no ledger, and a full disk or a missing table
 * must not be able to stop the event store draining. `AuditLog::record()` in this codebase takes the same position for the same reason.
 *
 * The method `handleBackgroundFinished` is named `handle...` ON PURPOSE: Laravel's listener discovery registers it for the event its first parameter names, so no line in a service
 * provider has to be added for it (the other four are registered in AppServiceProvider).
 */
class RecordScheduledTaskRun
{
    private const TABLE = 'g2g_platform_task_runs';

    public function starting(ScheduledTaskStarting $event): void
    {
        $this->guard(function () use ($event) {
            $key = $this->keyFor($event->task);
            $now = now()->format('Y-m-d H:i:s.v');

            // A run of this task that is still open is dead (see the class note).
            DB::table(self::TABLE)
                ->where('task_key', $key)
                ->whereNull('status')
                ->update([
                    'finished_at' => $now,
                    'status' => 'failed',
                    'output_head' => 'This run never reported that it finished (closed when the next run of the task started).',
                ]);

            DB::table(self::TABLE)->insert([
                'task_key' => $key,
                // NULL: a scheduled command belongs to the installation, not a tenant.
                'sub_institute_id' => null,
                'started_at' => $now,
                'host' => gethostname() ?: null,
            ]);
        });
    }

    public function finished(ScheduledTaskFinished $event): void
    {
        // A background run has only been LAUNCHED: its row stays open until `handleBackgroundFinished` closes it with the real exit code.
        if ($event->task->runInBackground) {
            return;
        }

        $exitCode = (int) ($event->task->exitCode ?? 0);
        $this->close($event->task, $event->runtime, $exitCode === 0 ? 'ok' : 'failed', $exitCode);
    }

    public function failed(ScheduledTaskFailed $event): void
    {
        $this->close($event->task, null, 'failed', (int) ($event->task->exitCode ?: 1), $event->exception->getMessage());
    }

    /** `schedule:finish` has reported the real end of a background run (it runs in its own process). */
    public function handleBackgroundFinished(ScheduledBackgroundTaskFinished $event): void
    {
        // No open row means this run was already closed (a second report) or its start was never recorded: nothing is written, rather than a row for a run nobody saw begin.
        $exitCode = (int) ($event->task->exitCode ?? 0);
        $this->close($event->task, null, $exitCode === 0 ? 'ok' : 'failed', $exitCode, null, false);
    }

    public function skipped(ScheduledTaskSkipped $event): void
    {
        $this->guard(function () use ($event) {
            $key = $this->keyFor($event->task);
            $now = now()->format('Y-m-d H:i:s.v');
            $reason = SchedulerGuards::skipReason($key);

            // A hold or a guard repeats every tick for as long as it lasts: when the last row of this task is the same skip, only its end time moves.
            if ($reason !== null) {
                $last = DB::table(self::TABLE)->where('task_key', $key)->orderByDesc('id')->first(['id', 'status', 'output_head']);

                if ($last !== null && $last->status === 'skipped' && $last->output_head === $reason) {
                    DB::table(self::TABLE)->where('id', $last->id)->update(['finished_at' => $now]);

                    return;
                }
            }

            // A skip has no duration and no exit code - it did not run. Recorded as its own status rather than folded into 'failed': a skip is the scheduler working as
            // configured, and calling it a failure would cry wolf on every overlapping long job.
            DB::table(self::TABLE)->insert([
                'task_key' => $key,
                'sub_institute_id' => null,
                'started_at' => $now,
                'finished_at' => $now,
                'status' => 'skipped',
                'host' => gethostname() ?: null,
                'output_head' => $reason ?? 'Skipped: the previous run had not finished.',
            ]);
        });
    }

    /**
     * Close the open row of this task. When there is none, the run is written as one complete row rather than dropped: a run that happened is worth more than a tidy pair (the
     * task was run directly, or the table was created while it ran).
     *
     * A foreground command that returns a failing exit code raises BOTH `ScheduledTaskFinished` and `ScheduledTaskFailed`; the second finds the row already closed as failed and
     * only adds the exception text to it, so the run is still one row.
     */
    private function close(ScheduledEvent $task, ?float $runtime, string $status, int $exitCode, ?string $note = null, bool $insertWhenNoneOpen = true): void
    {
        $this->guard(function () use ($task, $runtime, $status, $exitCode, $note, $insertWhenNoneOpen) {
            $key = $this->keyFor($task);
            $now = now();

            $open = DB::table(self::TABLE)
                ->where('task_key', $key)
                ->whereNull('status')
                ->orderByDesc('started_at')
                ->orderByDesc('id')
                ->first(['id', 'started_at']);

            if ($open === null && $note !== null) {
                // the failure notice that follows an already-closed failed row
                $last = DB::table(self::TABLE)->where('task_key', $key)->orderByDesc('id')->first(['id', 'status', 'output_head']);

                if ($last !== null && $last->status === 'failed') {
                    $head = trim((string) $last->output_head);
                    DB::table(self::TABLE)->where('id', $last->id)->update(['output_head' => mb_substr($head === '' ? $note : $head . "\n" . $note, 0, 2000)]);

                    return;
                }
            }

            if ($open === null && ! $insertWhenNoneOpen) {
                return;
            }

            $output = $this->output($task) ?? $note;
            $values = [
                'finished_at' => $now->format('Y-m-d H:i:s.v'),
                'status' => $status,
                'exit_code' => $exitCode,
                'duration_ms' => $runtime !== null
                    ? (int) round($runtime * 1000)
                    : ($open !== null ? (int) Carbon::parse($open->started_at)->diffInMilliseconds($now) : null),
                'output_head' => $output,
            ];

            if ($open !== null) {
                DB::table(self::TABLE)->where('id', $open->id)->update($values);

                return;
            }

            DB::table(self::TABLE)->insert($values + [
                'task_key' => $key,
                'sub_institute_id' => null,
                'started_at' => $now->format('Y-m-d H:i:s.v'),
                'host' => gethostname() ?: null,
            ]);
        });
    }

    /**
     * The same key `ScheduleReader` derives, so the two agree without translation.
     *
     * Duplicating that logic would be two parsers of one string, and the one that drifts is the one that makes the console silently report nothing for a task.
     */
    private function keyFor(ScheduledEvent $task): string
    {
        $command = $task->command;

        if (is_string($command) && preg_match('/artisan[\'"]?\s+(?:[\'"])?([a-z0-9:_-]+)/i', $command, $matches) === 1) {
            return $matches[1];
        }

        return 'event:' . substr(sha1($task->expression . '|' . $task->getSummaryForDisplay()), 0, 12);
    }

    /**
     * The first part of whatever the task wrote, where it was sent to a file.
     *
     * Bounded to 2,000 characters: a chatty command must not be able to fill the table, and the first lines are where the useful part of an error is.
     */
    private function output(ScheduledEvent $task): ?string
    {
        $path = $task->output ?? null;

        if (! is_string($path) || $path === '' || $path === '/dev/null' || $path === 'NUL' || ! is_file($path)) {
            return null;
        }

        try {
            $contents = (string) file_get_contents($path, false, null, 0, 4000);
        } catch (Throwable) {
            return null;
        }

        $contents = trim($contents);

        return $contents === '' ? null : mb_substr($contents, 0, 2000);
    }

    /**
     * Runs the write, and swallows anything it throws.
     *
     * Also checks the table exists (through information_schema: see SchedulerGuards), so a deployment that has not run the migration degrades to recording nothing rather than
     * failing every scheduled task on the box.
     */
    private function guard(callable $write): void
    {
        try {
            if (SchedulerGuards::tableExists(self::TABLE) !== true) {
                return;
            }

            $write();
        } catch (Throwable) {
            // Deliberately silent. See the class note.
        }
    }
}
