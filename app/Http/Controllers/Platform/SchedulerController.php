<?php

namespace App\Http\Controllers\Platform;

use App\Services\Events\EventRecorder;
use App\Services\Platform\PlatformRegistry;
use App\Services\Platform\ScheduleReader;
use App\Services\Platform\SchedulerGuards;
use App\Services\Platform\TaskRunLedger;
use App\Services\Platform\TenantTaskSchedule;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * What the platform runs on a timer.
 *
 * Read-only. The schedule itself is code — `routes/console.php` — and per-tenant
 * overrides are a later phase with a table behind them. Until that table exists there is
 * nothing here a write could legitimately change, and an endpoint that accepted a change
 * it could not persist would be worse than no endpoint.
 */
class SchedulerController extends PlatformController
{
    private const TABLE = 'g2g_platform_scheduled_tasks';

    private const MANUAL_RUN_LOCK_SECONDS = 7200;

    public function __construct(
        private readonly ScheduleReader $reader,
        private readonly PlatformRegistry $registry,
        private readonly EventRecorder $events,
    ) {
    }

    public function index(Request $request): JsonResponse
    {
        try {
            $scope = $this->scope($request);
            $module = trim((string) $request->input('module', ''));

            $payload = $this->reader->tasks($scope->selectedInstituteId);

            /*
             * A DECENTRALIZED TAB SEES ONLY ITS OWN MODULE'S TASKS.
             *
             * A task the catalogue does not declare (`task_key` null) has no module to
             * match, so it is excluded from every scoped view — it is still reported in
             * full on the central, unscoped hub, per `ScheduleReader`'s own note on why
             * an undeclared-but-running task must never be hidden there.
             */
            if ($module !== '') {
                $payload['tasks'] = array_values(array_filter(
                    $payload['tasks'],
                    fn (array $task) => $task['module'] === $module
                ));

                $payload['summary'] = [
                    'total' => count($payload['tasks']),
                    'failing' => count(array_filter($payload['tasks'], fn ($t) => $t['last_run_status'] === 'failed')),
                    'never_run' => count(array_filter($payload['tasks'], fn ($t) => ! $t['available']['last_run'])),
                    'configurable' => count(array_filter($payload['tasks'], fn ($t) => $t['tenant_scoped'])),
                    'overridden' => count(array_filter($payload['tasks'], fn ($t) => $t['overridden'])),
                    'disabled_here' => count(array_filter($payload['tasks'], fn ($t) => $t['disabled_here'])),
                ];
            }

            // The server's own clock when it answered, so "last ran ... ago" is measured against it and not against the visitor's computer.
            $payload['now'] = gmdate('Y-m-d\TH:i:s\Z');

            return $this->success('Scheduled tasks.', $payload);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    /**
     * Override a task's schedule for this organisation.
     *
     * ═══════════════════════════════════════════════════════════════════════
     * REFUSED FOR THE FOUR TASKS THAT CANNOT HONOUR ONE
     * ═══════════════════════════════════════════════════════════════════════
     *
     * `events:project` drains every organisation's events in one pass. There is
     * no sense in which it could run at 02:00 for one tenant and 06:00 for
     * another, so accepting a row for it would store a preference the scheduler
     * can never act on — a setting that looks like a control and is not.
     *
     * The catalogue marks which is which; this refuses the rest with the reason
     * rather than writing a row nothing will read.
     */
    public function save(Request $request): JsonResponse
    {
        try {
            $scope = $this->scope($request);

            $taskKey = trim((string) $request->input('task_key', ''));

            if (! $this->registry->hasScheduledTask($taskKey)) {
                return $this->failure('That is not a scheduled task this platform declares.', 422, [
                    'task_key' => ['Unknown task.'],
                ]);
            }

            if (! $this->registry->taskIsTenantScoped($taskKey)) {
                $reason = $this->registry->scheduledTasks()[$taskKey]['estate_reason']
                    ?? 'This task is not configurable per organisation.';

                return $this->failure(
                    'This task runs for the whole installation and cannot be scheduled per '
                    . 'organisation. ' . $reason,
                    422,
                    ['task_key' => ['Not configurable per organisation.']]
                );
            }

            /*
             * Resetting DELETES the row rather than writing today's default into
             * it. Storing the current default would freeze it: improving the
             * shipped schedule would then reach every tenant except the ones who
             * had once pressed Reset, which is the opposite of what they asked for.
             */
            if ($request->boolean('reset')) {
                $deleted = DB::table(self::TABLE)
                    ->where('sub_institute_id', $scope->selectedInstituteId)
                    ->where('task_key', $taskKey)
                    ->delete();

                return $this->success('Reset to the shipped schedule.', ['reset' => $deleted > 0]);
            }

            /*
             * WS-011. A TASK THAT RUNS LESS OFTEN THAN HOURLY HAS NO PASS AT AN ORGANISATION'S OWN TIME.
             *
             * `readiness:recompute` runs once a day, at 02:00. Saving "04:30" for one organisation
             * would store a time that no pass can serve, and `TenantTaskSchedule` could only ever
             * skip that organisation (see its class note). So for such a task the only things an
             * organisation can change are its switch and nothing else: a time other than the
             * shipped one is refused in a sentence, naming the fields that differ, and the stored
             * time is always the shipped one (an older save may have left another; it is not
             * carried forward). Sending the shipped time back is not a change.
             *
             * "Shipped" is read from the LIVE schedule, so this follows `routes/console.php` and
             * a task made hourly there becomes movable here with no edit.
             */
            $shipped = $this->shippedFields($taskKey);

            if ($shipped !== null && ! TenantTaskSchedule::canBeRetimed(implode(' ', $shipped))) {
                $changed = [];

                foreach ($shipped as $field => $value) {
                    $given = $request->input("schedule.$field");

                    if ($given !== null && (! is_scalar($given) || trim((string) $given) !== $value)) {
                        $changed[$field] = [TenantTaskSchedule::FIXED_TIME];
                    }
                }

                if ($changed !== []) {
                    return $this->failure(TenantTaskSchedule::FIXED_TIME, 422, $changed);
                }

                $fields = $shipped;
            } else {
                $fields = $this->cronFields($request, $taskKey, $scope->selectedInstituteId);

                if (is_string($fields)) {
                    return $this->failure($fields, 422, ['schedule' => [$fields]]);
                }
            }

            $values = $fields + [
                'updated_by' => $this->actor($scope),
                'updated_at' => now(),
                'created_at' => now(),
            ];

            if ($request->exists('disabled')) {
                $values['disabled'] = $request->boolean('disabled');
            }

            DB::table(self::TABLE)->updateOrInsert(
                [
                    'sub_institute_id' => $scope->selectedInstituteId,
                    'task_key' => $taskKey,
                ],
                $values
            );

            return $this->success('Schedule saved.', [
                'task_key' => $taskKey,
                'expression' => implode(' ', array_values($fields)),
            ]);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    /**
     * Run one tenant-scoped task now, for this organisation only.
     *
     * ═══════════════════════════════════════════════════════════════════════
     * WHY ONLY THE TWO TENANT-SCOPED TASKS ACCEPT THIS
     * ═══════════════════════════════════════════════════════════════════════
     *
     * `leave:escalate` and `readiness:recompute` genuinely process one organisation
     * when given `--tenant=`. The other four drain the whole installation in a single
     * pass — there is no sense in which "run certifications:scan-expiry for MY
     * organisation" is a real action, so offering the button for them would accept a
     * click and do something other than what it promised. `save()` above refuses an
     * override for the same four, for the same reason.
     *
     * The run is synchronous and its own ledger entry — real, not simulated: this calls
     * the actual artisan command via `Artisan::call()` and records whatever it actually
     * did, through the same `TaskRunLedger` the scheduled passes use, so a manual run and
     * a scheduled one are indistinguishable in the history afterward. A failure here is
     * also the one case in this file with a real tenant to attribute it to, so — unlike
     * the scheduled hooks in `routes/console.php`, which have none — it is worth emitting
     * `platform.scheduler.task_run_failed` so the failure lands in this organisation's
     * own audit log, not just the estate-wide ledger.
     *
     * ── WHAT IT REFUSES, AND WHAT IT RECORDS (WS-012) ───────────────────────────
     *
     * It used to run whatever it was asked to, whenever. Now, before anything starts:
     *
     *   - A HELD task (`SCHEDULER_HOLD`) is refused with the reason it is held. A hold
     *     exists because a first start would act for good on a backlog; the button must
     *     not be a way round it. Releasing it is the person who looks after the server's
     *     decision, so the sentence says it cannot be done from here.
     *   - A task whose SCHEDULED run is going right now (the scheduler's own overlap
     *     lock) is refused: two passes at once is exactly what the lock exists to stop.
     *     A manual run has its own task-and-organisation lock, so two people pressing
     *     the button at the same moment cannot start that same run twice.
     *
     * The ledger row is written under the ARTISAN COMMAND NAME, the key a scheduled run is
     * written under and the one the Scheduler screen's "last run" reads. It was written
     * under the catalogue key, which nothing reads, so a manual run never showed. The row
     * carries the organisation it was run for, and the screen shows it only to that
     * organisation (`ScheduleReader::lastRuns()`).
     */
    public function runNow(Request $request): JsonResponse
    {
        try {
            $scope = $this->scope($request);

            $taskKey = trim((string) $request->input('task_key', ''));

            if (! $this->registry->hasScheduledTask($taskKey)) {
                return $this->failure('That is not a scheduled task this platform declares.', 422, [
                    'task_key' => ['Unknown task.'],
                ]);
            }

            if (! $this->registry->taskIsTenantScoped($taskKey)) {
                $reason = $this->registry->scheduledTasks()[$taskKey]['estate_reason']
                    ?? 'This task is not configurable per organisation.';

                return $this->failure(
                    'This task runs for the whole installation and cannot be run for one '
                    . 'organisation. ' . $reason,
                    422,
                    ['task_key' => ['Not configurable per organisation.']]
                );
            }

            if (SchedulerGuards::isHeld($taskKey)) {
                return $this->failure(
                    'This task is on hold, so it was not run. ' . ucfirst(SchedulerGuards::heldReason($taskKey))
                    . '. Whoever looks after the server has to release the hold; it cannot be released from this screen.',
                    422,
                    ['task_key' => ['On hold.']]
                );
            }

            $command = $this->registry->scheduledTasks()[$taskKey]['command'] ?? null;

            if (! is_string($command) || $command === '') {
                return $this->failure('This task has no command declared to run.', 422);
            }

            if ($this->reader->isRunning($command)) {
                return $this->failure(
                    'This task is already running, started by the schedule, so it was not run again. Try again in a few minutes.',
                    422,
                    ['task_key' => ['Already running.']]
                );
            }

            $tenantId = $scope->selectedInstituteId;
            $label = (string) ($this->registry->scheduledTasks()[$taskKey]['label'] ?? $taskKey);

            $manualLock = Cache::lock(
                'platform:scheduler:run-now:' . $tenantId . ':' . $taskKey,
                self::MANUAL_RUN_LOCK_SECONDS
            );

            if (! $manualLock->get()) {
                return $this->failure(
                    'This task is already running, started by another Run now request, so it was not run again. Try again in a few minutes.',
                    422,
                    ['task_key' => ['Already running.']]
                );
            }

            try {
                // The command name, not the catalogue key: see the note above. The id keeps `finish()` on THIS run's row now that the key is shared with scheduled runs.
                $ledgerId = TaskRunLedger::start($command, $tenantId);

                try {
                    $exitCode = Artisan::call($command, ['--tenant' => $tenantId]);
                    $output = Artisan::output();
                } catch (Throwable $runFailure) {
                    // The command threw rather than returning a failing exit code — still a
                    // failure, and still worth recording as one rather than losing the row.
                    $exitCode = 1;
                    $output = $runFailure->getMessage();
                }

                TaskRunLedger::finish($command, $exitCode, $output, $ledgerId);

                if ($exitCode !== 0) {
                    $this->events->record(
                        type: 'platform.scheduler.task_run_failed',
                        subInstituteId: $tenantId,
                        entityType: 'scheduled_task',
                        entityId: null,
                        actorId: $scope->userId,
                        payload: [
                            'task_key' => $taskKey,
                            'command' => $command,
                            'exit_code' => $exitCode,
                            'triggered_by' => 'run_now',
                        ],
                    );
                }

                // Says WHAT ran and for whom, not just that something did (WS-012). `command`, `label`
                // and `sub_institute_id` are new; the rest is what the screen already reads.
                return $this->success(
                    $exitCode === 0
                        ? "{$label} ran for your organisation."
                        : "{$label} ran for your organisation and reported a failure.",
                    [
                        'task_key' => $taskKey,
                        'command' => $command,
                        'label' => $label,
                        'sub_institute_id' => $tenantId,
                        'exit_code' => $exitCode,
                        'ok' => $exitCode === 0,
                        'output' => mb_substr(trim($output), 0, 4000),
                    ]
                );
            } finally {
                $manualLock->release();
            }
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    /**
     * The five cron fields from the request, merged onto whatever is stored.
     *
     * Returns a problem sentence instead when one of them is not a cron field.
     * A partial save is supported on purpose — the screen edits one field at a
     * time — so an absent field keeps its current value rather than resetting to
     * the shipped default, which would undo the rest of somebody's edit.
     *
     * @return array<string, string>|string
     */
    private function cronFields(Request $request, string $taskKey, int $tenantId): array|string
    {
        $existing = DB::table(self::TABLE)
            ->where('sub_institute_id', $tenantId)
            ->where('task_key', $taskKey)
            ->first();

        $shipped = $this->registry->scheduledTasks()[$taskKey]['schedule'] ?? [];

        $out = [];

        foreach (['minute', 'hour', 'day', 'month', 'day_of_week'] as $field) {
            $value = $request->input("schedule.$field")
                ?? $existing->$field
                ?? $shipped[$field]
                ?? '*';

            $value = trim((string) $value);

            /*
             * A deliberately narrow grammar: `*`, a number, a list, a range, or a
             * step. It covers everything the screen can produce and refuses the
             * rest, because a malformed expression does not fail loudly — the task
             * simply stops running, and nobody finds out until something that
             * depended on it is wrong.
             */
            if (! preg_match('#^(\*|\d+|\d+(,\d+)+|\d+-\d+|\*/\d+|\d+-\d+/\d+)$#', $value)) {
                return "\"{$value}\" is not a valid {$field} — use *, a number, 1,15, 1-5 or */10.";
            }

            $out[$field] = $value;
        }

        return $out;
    }

    /**
     * The five fields of a task's SHIPPED schedule, read from the live schedule by the artisan command the catalogue binds the task to. Null when the task has no command
     * or the schedule does not carry it.
     *
     * @return array<string, string>|null
     */
    private function shippedFields(string $taskKey): ?array
    {
        $command = $this->registry->scheduledTasks()[$taskKey]['command'] ?? null;

        return is_string($command) && $command !== '' ? $this->reader->shippedFields($command) : null;
    }

    private function actor(\App\Services\Ai\AiRequestScope $scope): string
    {
        $name = DB::table('tbluser')->where('id', $scope->userId)->value('first_name');

        return trim(((string) $name) . ' (' . $scope->userId . ')');
    }
}
