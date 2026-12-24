<?php

namespace App\Services\Platform;

use Illuminate\Console\Scheduling\Event;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The run ledger's helpers for scheduled entries (`track()`) and for a run started by a person (`start()` / `finish()`, the Scheduler screen's "Run now").
 *
 * ═══════════════════════════════════════════════════════════════════════════
 * ONE WRITER PER SCHEDULED RUN (S1 / SCH, 7 Dec 2026)
 * ═══════════════════════════════════════════════════════════════════════════
 *
 * `track()` used to hang a `before()` and an `after()` hook on every entry, and the framework listener (`App\Listeners\RecordScheduledTaskRun`) wrote a row for the same run too,
 * a few milliseconds apart under another key: every run counted twice (the signals sync had 26 + 26 rows), and the hook rows of background jobs were never closed because their
 * `after()` only fires when `schedule:finish` completes. The LISTENER is now the only writer of a scheduled run (key = the artisan command name, which is what `ScheduleReader`,
 * the event-bus tile and the GTM health read), and it closes a background run when the framework reports it finished.
 *
 * `track()` stays because every call site uses it. It writes nothing and registers no callback; it carries the HOLD (see SchedulerGuards) and keeps the one job the old hooks did as a
 * side effect: it makes sure the command's output goes to a file, so the ledger can keep the first part of what the command printed.
 *
 * ── `start()` / `finish()` ──────────────────────────────────────────────────
 * Used by "Run now" (SchedulerController::runNow), which has no framework events to listen to. A manual run is its own ledger row under the ARTISAN COMMAND NAME (`readiness:recompute`),
 * the same key a scheduled run is written under, with the organisation it was run for. It was once written under the catalogue key (`readiness.recompute`), which nothing reads: the
 * Scheduler screen's "last run" never showed a manual run (WS-012). `start()` hands back the id of its row and `finish()` closes THAT row, because the key is now shared with
 * scheduled runs: the newest open row of the key could be a scheduled run's. Neither method can fail the caller: a ledger problem must never be the reason a task, or a button,
 * fails. They ask `information_schema` whether the table exists, not `Schema::hasTable()` (see SchedulerGuards).
 *
 * ── WHAT A ROW'S `status` CAN BE ───────────────────────────────────────────────
 * `ok` or `failed`: the run finished (a scheduled run: written by the listener; a manual run: by `finish()`). `skipped`: a scheduled run that did not start, because the task is held,
 * a guard stopped it, or the previous run was still going (listener only; it has no exit code and no duration). NULL: still running, or it never reported (the next run of the task
 * closes it as `failed` and says so). The table's own migration comment lists only `ok | failed`; it predates `skipped`.
 */
class TaskRunLedger
{
    private const TABLE = 'g2g_platform_task_runs';

    /**
     * What every scheduled entry in `routes/console.php` passes through, with its catalogue key (`config/platform_services.php`, `tasks`). Returns the entry so the call sites keep
     * chaining. It writes nothing and registers no `before` / `after` callback. It does two things:
     *
     *   1. THE HOLD. The entry gets a `skip()` that asks `SchedulerGuards::isHeld($taskKey)` each time it falls due, so naming ANY task key in `SCHEDULER_HOLD` stops that task from
     *      starting, with no edit to its line; and, when it is held right now, its description says so and why (the Scheduler screen shows the description). A new entry is therefore
     *      holdable the day it is added, provided it passes through here, which every entry must.
     *   2. THE OUTPUT FILE. The command's output is sent to a file, so the run ledger can keep the first part of what it printed (the same file the framework picks when an
     *      `after(fn (Stringable $output) ...)` hook asks for the output; an entry that already sends its output somewhere keeps that).
     */
    public static function track(Event $event, string $taskKey): Event
    {
        // Windows only: Illuminate\Console\Scheduling\CommandBuilder wraps a background event as
        // `start /b cmd /v:on /c "(... & schedule:finish ...)"`, and on this host the started process
        // inherits the scheduler's own output pipe handle, so schedule:run's wait on that pipe never
        // returns. Confirmed live on 2026-12-23: g2g:graph-drain sat as "Running ... in background" for
        // 10+ minutes and blocked every later tick (schedule:run runs due entries in sequence within one
        // process). Every entry passed through here already tolerates running inline — it has its own
        // withoutOverlapping() — so background mode is simply turned off on Windows; Linux keeps it.
        if ($event->runInBackground && windows_os()) {
            $event->runInBackground = false;
        }

        $event->skip(static fn (): bool => SchedulerGuards::isHeld($taskKey));

        if (SchedulerGuards::isHeld($taskKey)) {
            $event->description(SchedulerGuards::describe($taskKey, (string) $event->description));
        }

        if ($event->output === $event->getDefaultOutput()) {
            $event->sendOutputTo(storage_path('logs/schedule-' . sha1($event->mutexName()) . '.log'));
        }

        return $event;
    }

    /**
     * A run started by a person. `$tenantId` is the organisation the run was for (the scheduled passes have none: they are estate-wide).
     *
     * @return int|null the id of the row written, to hand back to `finish()`; null when nothing could be written (no table, or a ledger problem)
     */
    public static function start(string $taskKey, ?int $tenantId = null): ?int
    {
        try {
            if (SchedulerGuards::tableExists(self::TABLE) !== true) {
                return null;
            }

            return (int) DB::table(self::TABLE)->insertGetId([
                'task_key' => $taskKey,
                'sub_institute_id' => $tenantId,
                // Explicit millisecond formatting, not a bare `now()` - the column is DATETIME(3), but Carbon's default __toString() is 'Y-m-d H:i:s' with no fractional part, which
                // would silently round every row to the second. Same pattern EventRecorder uses for occurred_at/recorded_at.
                'started_at' => now()->format('Y-m-d H:i:s.v'),
                'host' => gethostname() ?: null,
            ]);
        } catch (Throwable) {
            // See class note: a ledger write must never be why a task or a button fails.
            return null;
        }
    }

    /**
     * Close a run started by a person. With the `$rowId` `start()` returned, THAT row is closed; without one (a caller that kept none) the newest open row of the key is,
     * which is the old behaviour and is only safe where no scheduled run of the same key can be open.
     */
    public static function finish(string $taskKey, int $exitCode, string $output = '', ?int $rowId = null): void
    {
        try {
            if (SchedulerGuards::tableExists(self::TABLE) !== true) {
                return;
            }

            $row = $rowId !== null
                // The row is this call's own, so it is closed whatever its status says: the listener closes every open row of a key as `failed` when a scheduled run of the same
                // task starts, and this run's true outcome is better than that guess.
                ? DB::table(self::TABLE)->where('id', $rowId)->where('task_key', $taskKey)->first(['id', 'started_at'])
                : DB::table(self::TABLE)
                    ->where('task_key', $taskKey)
                    ->whereNull('status')
                    ->orderByDesc('started_at')
                    ->orderByDesc('id')
                    ->first(['id', 'started_at']);

            // No matching "started" row is a real possibility - e.g. the table was created after this run's start() had already returned without writing one. Nothing to close out,
            // so nothing is written rather than guessing a start time this run never had.
            if ($row === null) {
                return;
            }

            $startedAt = Carbon::parse($row->started_at);
            $finishedAt = now();

            DB::table(self::TABLE)->where('id', $row->id)->update([
                'finished_at' => $finishedAt->format('Y-m-d H:i:s.v'),
                'status' => $exitCode === 0 ? 'ok' : 'failed',
                'exit_code' => $exitCode,
                'duration_ms' => $startedAt->diffInMilliseconds($finishedAt),
                'output_head' => $output === '' ? null : mb_substr(trim($output), 0, 2000),
            ]);
        } catch (Throwable) {
            // See class note.
        }
    }
}
