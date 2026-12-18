<?php

namespace App\Domain\Automation\Engine;

use App\Domain\Automation\Approval\ApprovalSteps;
use App\Domain\Automation\Condition\ConditionEvaluator;
use App\Domain\Automation\Registry\ActionContext;
use App\Domain\Automation\Registry\ActionDef;
use App\Domain\Automation\Registry\ActionRefused;
use App\Domain\Automation\Registry\ProviderRegistry;
use App\Domain\Automation\Registry\RetryableActionException;
use App\Domain\Automation\Support\Audit;
use App\Domain\Automation\Support\Status;
use App\Domain\Automation\Support\Tables;
use App\Domain\Automation\Support\TargetResolver;
use App\Domain\Automation\Support\Template;
use App\Domain\Automation\Support\Utc;
use App\Services\Organization\TenantSettings;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Takes due runs and does what they say, one step at a time, safely.
 *
 * ── THE FIVE GUARANTEES, AND WHERE EACH LIVES ───────────────────────────────────────────────────────────────────────────────────────────
 *
 *   1. ONE WORKER PER RUN.        claim() is a compare-and-set UPDATE (`... WHERE id = ? AND status IN ('queued','waiting')`): the database answers "1 row" to exactly one
 *                                 process. No SKIP LOCKED, no row lock held across a step: it works on MariaDB 10.1.
 *   2. A STEP IS DONE AT MOST ONCE. UNIQUE(run_id, step_key) plus the idempotency key handed to the action: a repeat (a retry, a crashed worker, a re-queued run) finds
 *                                 the step `succeeded` and skips it, or calls the action again with the SAME key, which the action must absorb.
 *   3. A CRASH IS NOT A LOSS.     the claim carries a lease; Reaper puts a run whose lease ran out back in the queue (the steps already done stay done).
 *   4. A FAILURE IS A SENTENCE.   an action refuses with a plain sentence (ActionRefused), or the failure is retried with backoff, or the person sees a generic
 *                                 sentence and the real exception goes to the log. Never SQL, never a stack trace, on a screen.
 *   5. NOBODY RUNS WITH ACCESS THEY NO LONGER HAVE.   RunAsGuard runs before the first step.
 *
 * ── A RUN IS NEVER LEFT HALF-DESCRIBED ──────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * Every exit writes the run's status and, for a failure, its reason: succeeded, failed (reason), skipped (reason: the owner lost access), cancelled (by a person,
 * seen between steps), waiting (a `wait` step or a retry, with wake_at), or back to queued when the tick's time budget ran out between steps.
 */
final class RunExecutor
{
    private string $worker;

    public function __construct(
        private readonly ProviderRegistry $registry,
        private readonly RunAsGuard $guard = new RunAsGuard(),
        private readonly ConditionEvaluator $conditions = new ConditionEvaluator(),
        private readonly ApprovalSteps $approvals = new ApprovalSteps(),
    ) {
        // host:pid:random, so two workers on one host (or one worker after a restart) can never mistake each other's claim for their own.
        $this->worker = mb_substr((string) (gethostname() ?: 'host') . ':' . getmypid() . ':' . Str::lower(Str::random(6)), 0, 120);
    }

    public function worker(): string
    {
        return $this->worker;
    }

    // ─── taking work ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Claim and execute due runs, fairly across organisations, until the batch or the deadline is reached.
     *
     * @return array{claimed: int, succeeded: int, failed: int, waiting: int, skipped: int}
     */
    public function runDue(CarbonImmutable $now, CarbonImmutable $deadline, int $batch, ?int $tenant = null): array
    {
        $stats = ['claimed' => 0, 'succeeded' => 0, 'failed' => 0, 'waiting' => 0, 'skipped' => 0];
        $nowStr = Utc::str($now);

        $rows = DB::table(Tables::RUN)->where(function ($q) use ($nowStr) {
            $q->where(fn ($q) => $q->where('status', Status::RUN_QUEUED)->where(fn ($q) => $q->whereNull('not_before')->orWhere('not_before', '<=', $nowStr)))
                ->orWhere(fn ($q) => $q->where('status', Status::RUN_WAITING)->where('wake_at', '<=', $nowStr));
        })->when($tenant, fn ($q) => $q->where('sub_institute_id', $tenant))->orderBy('id')->limit(max(1, $batch) * 4)->get(['id', 'sub_institute_id']);

        // One organisation with a long queue must not starve the others: take one run per organisation in turn.
        $byTenant = $rows->groupBy('sub_institute_id')->map(fn ($g) => $g->pluck('id')->values()->all())->all();
        $order = [];
        while (count($order) < $batch && $byTenant !== []) {
            foreach ($byTenant as $t => $ids) {
                $order[] = array_shift($ids);
                $byTenant[$t] = $ids;
                if ($ids === []) {
                    unset($byTenant[$t]);
                }
                if (count($order) >= $batch) {
                    break;
                }
            }
        }

        foreach ($order as $id) {
            if (Utc::now()->greaterThanOrEqualTo($deadline)) {
                break;
            }
            $run = $this->claim((int) $id, Utc::now());
            if ($run === null) {
                continue;   // another worker took it: exactly what the claim is for
            }
            $stats['claimed']++;
            $outcome = $this->execute($run, $deadline);
            if (isset($stats[$outcome])) {
                $stats[$outcome]++;
            }
        }

        return $stats;
    }

    /** Compare-and-set claim. Returns the claimed run, or null when someone else got it (or it is not due any more). */
    public function claim(int $runId, CarbonImmutable $now): ?object
    {
        $nowStr = Utc::str($now);
        $lease = $now->addSeconds((int) config('automation.tick.lease_seconds', 300));

        $claimed = DB::table(Tables::RUN)->where('id', $runId)->where(function ($q) use ($nowStr) {
            $q->where(fn ($q) => $q->where('status', Status::RUN_QUEUED)->where(fn ($q) => $q->whereNull('not_before')->orWhere('not_before', '<=', $nowStr)))
                ->orWhere(fn ($q) => $q->where('status', Status::RUN_WAITING)->where('wake_at', '<=', $nowStr));
        })->update([
            'status' => Status::RUN_RUNNING,
            'claimed_by' => $this->worker,
            'claimed_at' => Utc::ms($now),
            'lease_expires_at' => Utc::str($lease),
            'attempt' => DB::raw('attempt + 1'),
            'started_at' => DB::raw("COALESCE(started_at, '" . Utc::ms($now) . "')"),
            'wake_at' => null,
            'updated_at' => $nowStr,
        ]);

        return $claimed === 1 ? DB::table(Tables::RUN)->where('id', $runId)->first() : null;
    }

    // ─── doing it ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Execute a claimed run. Returns what happened to it: succeeded, failed, waiting, skipped or released (given back unfinished).
     */
    public function execute(object $run, CarbonImmutable $deadline): string
    {
        $automation = DB::table(Tables::AUTOMATION)->where('id', $run->automation_id)->first();
        $version = DB::table(Tables::VERSION)->where('id', $run->version_id)->first();
        if ($automation === null || $version === null) {
            return $this->fail($run, null, 'The workflow this run belongs to no longer exists.');
        }

        $refusal = $this->guard->refusal($automation, (int) $run->version_id);
        if ($refusal !== null) {
            $this->finish($run, Status::RUN_SKIPPED, $refusal);
            Lifecycle::pause($automation, $refusal);

            return 'skipped';
        }

        $definition = json_decode((string) $version->definition, true) ?: [];
        $settings = (array) ($definition['settings'] ?? []);
        $steps = (array) ($definition['steps'] ?? []);
        $facts = $this->facts($run, $automation);
        $maxAttempts = max(1, (int) ($settings['retries'] ?? 3) + 1);

        foreach ($steps as $position => $step) {
            if (! $this->stillMine($run)) {
                return 'released';   // cancelled by a person, or the lease ran out and someone else holds it now
            }
            if (Utc::now()->greaterThanOrEqualTo($deadline)) {
                $this->release($run);

                return 'released';
            }

            $key = (string) $step['key'];
            $row = $this->stepRow($run, $step, $position);
            if (in_array($row->status, [Status::STEP_SUCCEEDED, Status::STEP_SKIPPED], true)) {
                continue;
            }

            if (! $this->conditions->passes((array) ($step['when'] ?? []), $facts)) {
                $this->closeStep($row, Status::STEP_SKIPPED, 0, 'Skipped: its condition was not met.');

                continue;
            }

            if (($step['type'] ?? '') === 'wait') {
                $outcome = $this->waitStep($run, $row, (array) ($step['params'] ?? []));
                if ($outcome === 'waiting') {
                    return 'waiting';
                }
                $this->refreshLease($run);

                continue;
            }

            if (($step['type'] ?? '') === 'approval') {
                $outcome = $this->approvalStep($run, $automation, $row, $step, $facts, $settings);
                if ($outcome === 'stopped') {
                    $this->succeed($run);   // a "no" is an answer, not an error: the run ends here as done, with the sentence that says who said no

                    return 'succeeded';
                }
                if ($outcome !== 'done') {
                    return $outcome;   // waiting for the answer, failed (nobody could be asked) or released
                }
                $this->refreshLease($run);

                continue;
            }

            // A step waiting for its next attempt is not tried early.
            if ($row->status === Status::STEP_RETRY_WAIT && $row->next_attempt_at !== null && Utc::parse($row->next_attempt_at)->greaterThan(Utc::now())) {
                $this->sleep($run, Utc::parse($row->next_attempt_at));

                return 'waiting';
            }

            $action = $this->registry->action((string) $step['type']);
            if ($action === null) {
                $this->closeStep($row, Status::STEP_FAILED, 0, null, 'This step is not available any more.');

                return $this->fail($run, $automation, 'A step of this workflow is not available any more.', $settings);
            }

            $attempt = (int) $row->attempt + 1;
            DB::table(Tables::STEP)->where('id', $row->id)->update(['status' => Status::STEP_RUNNING, 'attempt' => $attempt, 'started_at' => $row->started_at ?? Utc::ms(Utc::now()), 'error' => null]);

            try {
                $result = ($action->runner)($this->context($run, $automation, $key, $facts), $this->render((array) ($step['params'] ?? []), $action, $facts));
                $this->closeStep($row, Status::STEP_SUCCEEDED, $result->records, $result->message, null, $attempt);
                $this->refreshLease($run);
            } catch (ActionRefused $e) {
                $this->closeStep($row, Status::STEP_FAILED, 0, null, $e->getMessage(), $attempt);

                return $this->fail($run, $automation, $e->getMessage(), $settings);
            } catch (Throwable $e) {
                if ($this->transient($e) && $attempt < $maxAttempts) {
                    $wake = Utc::now()->addMinutes($this->backoffMinutes($attempt));
                    DB::table(Tables::STEP)->where('id', $row->id)->update([
                        'status' => Status::STEP_RETRY_WAIT, 'next_attempt_at' => Utc::str($wake),
                        'error' => $e instanceof RetryableActionException ? mb_substr($e->getMessage(), 0, 500) : 'It could not be done just now, so it will be tried again.',
                    ]);
                    $this->sleep($run, $wake);

                    return 'waiting';
                }
                $message = $e instanceof RetryableActionException ? $e->getMessage() : 'This step could not be completed. The problem has been recorded for the team.';
                if (! ($e instanceof RetryableActionException)) {
                    report($e);
                }
                $this->closeStep($row, Status::STEP_FAILED, 0, null, $message, $attempt);

                return $this->fail($run, $automation, $message, $settings);
            }
        }

        $this->succeed($run);

        return 'succeeded';
    }

    // ─── steps ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** The step's row, created on first sight. UNIQUE(run_id, step_key) is what makes a second creation impossible. */
    private function stepRow(object $run, array $step, int $position): object
    {
        $key = (string) $step['key'];
        $existing = DB::table(Tables::STEP)->where('run_id', $run->id)->where('step_key', $key)->first();
        if ($existing !== null) {
            return $existing;
        }

        DB::table(Tables::STEP)->insertOrIgnore([
            'sub_institute_id' => $run->sub_institute_id,
            'run_id' => $run->id,
            'step_key' => $key,
            'step_type' => mb_substr((string) $step['type'], 0, 48),
            'position' => $position,
            'status' => Status::STEP_PENDING,
            'attempt' => 0,
            'idempotency_key' => sha1($run->sub_institute_id . '|' . $run->automation_id . '|' . $run->id . '|' . $key),
            'records_affected' => 0,
        ]);

        return DB::table(Tables::STEP)->where('run_id', $run->id)->where('step_key', $key)->first();
    }

    private function closeStep(object $row, string $status, int $records, ?string $result = null, ?string $error = null, ?int $attempt = null): void
    {
        $update = [
            'status' => $status, 'records_affected' => max(0, $records), 'result' => $result === null ? null : mb_substr($result, 0, 1000),
            'error' => $error === null ? null : mb_substr($error, 0, 500), 'next_attempt_at' => null, 'finished_at' => Utc::ms(Utc::now()),
        ];
        if ($attempt !== null) {
            $update['attempt'] = $attempt;
        }
        if ($row->started_at === null) {
            $update['started_at'] = Utc::ms(Utc::now());
        }
        DB::table(Tables::STEP)->where('id', $row->id)->update($update);
    }

    /**
     * A durable delay. First arrival: the step goes `waiting` until its wake time and the run sleeps. Arrival after the wake time: the step is done and the run
     * carries on. Arrival BEFORE the wake time (an early claim): the run goes back to sleep for the rest.
     *
     * @param  array<string, mixed>  $params
     */
    private function waitStep(object $run, object $row, array $params): string
    {
        $now = Utc::now();

        if ($row->status === Status::STEP_WAITING && $row->next_attempt_at !== null) {
            $wake = Utc::parse($row->next_attempt_at);
            if ($wake->greaterThan($now)) {
                $this->sleep($run, $wake);

                return 'waiting';
            }
            $this->closeStep($row, Status::STEP_SUCCEEDED, 0, 'Waited, then carried on.');

            return 'done';
        }

        $minutes = (int) ($params['amount'] ?? 0) * (['minutes' => 1, 'hours' => 60, 'days' => 1440][(string) ($params['unit'] ?? 'hours')] ?? 60);
        $wake = $now->addMinutes(max(1, $minutes));
        DB::table(Tables::STEP)->where('id', $row->id)->update([
            'status' => Status::STEP_WAITING, 'next_attempt_at' => Utc::str($wake), 'started_at' => Utc::ms($now),
            'result' => 'Waiting until ' . $wake->format('Y-m-d H:i') . ' UTC.',
        ]);
        $this->sleep($run, $wake);

        return 'waiting';
    }

    /**
     * A question put to a person. First arrival: the question is opened, the people asked are told, the step goes `waiting` and the run sleeps for a short look
     * (`approval.poll_minutes`). Later arrivals read the answer: approved = the step is done and the run carries on, rejected = the step is done and the run ends
     * here ("stopped"), still open = sleep again. The decision itself wakes the run at once (Approval\ApprovalInbox), so the look is only for what nothing wakes.
     *
     * @param  array<string, mixed>  $step
     * @param  array<string, mixed>  $facts
     * @param  array<string, mixed>  $settings
     * @return string waiting, done, stopped, failed or released
     */
    private function approvalStep(object $run, object $automation, object $row, array $step, array $facts, array $settings): string
    {
        $action = $this->registry->action('approval');
        $params = $action === null ? (array) ($step['params'] ?? []) : $this->render((array) ($step['params'] ?? []), $action, $facts);
        $maxAttempts = max(1, (int) ($settings['retries'] ?? 3) + 1);

        try {
            $answer = $this->approvals->arrive($this->context($run, $automation, (string) $row->step_key, $facts), $row, $params);
        } catch (ActionRefused $e) {
            $this->closeStep($row, Status::STEP_FAILED, 0, null, $e->getMessage());

            return $this->fail($run, $automation, $e->getMessage(), $settings);
        } catch (Throwable $e) {
            $attempt = (int) $row->attempt + 1;
            if ($this->transient($e) && $attempt < $maxAttempts) {
                DB::table(Tables::STEP)->where('id', $row->id)->update(['attempt' => $attempt]);
                $this->sleep($run, Utc::now()->addMinutes($this->backoffMinutes($attempt)));

                return 'waiting';
            }
            $message = $e instanceof RetryableActionException ? $e->getMessage() : 'This step could not be completed. The problem has been recorded for the team.';
            if (! ($e instanceof RetryableActionException)) {
                report($e);
            }
            $this->closeStep($row, Status::STEP_FAILED, 0, null, $message, $attempt);

            return $this->fail($run, $automation, $message, $settings);
        }

        if ($answer['state'] === 'waiting') {
            DB::table(Tables::STEP)->where('id', $row->id)->update([
                'status' => Status::STEP_WAITING, 'next_attempt_at' => Utc::str($answer['wake']), 'started_at' => $row->started_at ?? Utc::ms(Utc::now()),
                'result' => mb_substr($answer['text'], 0, 1000), 'error' => null,
            ]);
            $this->sleep($run, $answer['wake']);

            return 'waiting';
        }

        $this->closeStep($row, Status::STEP_SUCCEEDED, 0, $answer['text']);

        return $answer['state'] === 'approved' ? 'done' : 'stopped';
    }

    // ─── run-level exits ───────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** The run sleeps until `$wake`: status waiting, lease released. */
    private function sleep(object $run, CarbonImmutable $wake): void
    {
        DB::table(Tables::RUN)->where('id', $run->id)->where('status', Status::RUN_RUNNING)->where('claimed_by', $this->worker)
            ->update(['status' => Status::RUN_WAITING, 'wake_at' => Utc::str($wake), 'claimed_by' => null, 'lease_expires_at' => null, 'updated_at' => Utc::str(Utc::now())]);
    }

    /** Give a run back unfinished (the tick ran out of time): queued, lease released; its done steps stay done. */
    private function release(object $run): void
    {
        DB::table(Tables::RUN)->where('id', $run->id)->where('status', Status::RUN_RUNNING)->where('claimed_by', $this->worker)
            ->update(['status' => Status::RUN_QUEUED, 'claimed_by' => null, 'lease_expires_at' => null, 'updated_at' => Utc::str(Utc::now())]);
    }

    private function succeed(object $run): void
    {
        $steps = DB::table(Tables::STEP)->where('run_id', $run->id)->orderBy('position')->get(['status', 'result', 'records_affected']);
        $done = $steps->where('status', Status::STEP_SUCCEEDED);
        $summary = $done->pluck('result')->filter(fn ($r) => $r !== null && $r !== '')->implode(' ');
        $records = (int) $done->sum('records_affected');

        DB::table(Tables::RUN)->where('id', $run->id)->where('claimed_by', $this->worker)->update([
            'status' => Status::RUN_SUCCEEDED, 'reason' => null, 'summary' => $summary === '' ? 'Nothing needed to be done.' : mb_substr($summary, 0, 500),
            'records_affected' => $records, 'finished_at' => Utc::ms(Utc::now()), 'claimed_by' => null, 'lease_expires_at' => null, 'updated_at' => Utc::str(Utc::now()),
        ]);
        Audit::record('automation.run_finished', (int) $run->sub_institute_id, (int) $run->automation_id, null, ['run_id' => (int) $run->id, 'records' => $records],
            'automation:run_finished:' . $run->id, 'automation_run', (int) $run->id);
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    private function fail(object $run, ?object $automation, string $reason, array $settings = []): string
    {
        $this->finish($run, Status::RUN_FAILED, $reason);
        if ($automation !== null) {
            Audit::record('automation.run_failed', (int) $run->sub_institute_id, (int) $run->automation_id, null, ['run_id' => (int) $run->id, 'reason' => $reason],
                'automation:run_failed:' . $run->id, 'automation_run', (int) $run->id);
            Lifecycle::pauseIfFailingRepeatedly($automation, (int) ($settings['pause_after_failures'] ?? 5));
        }

        return 'failed';
    }

    /** End a run in a terminal state, with its reason. */
    private function finish(object $run, string $status, string $reason): void
    {
        DB::table(Tables::RUN)->where('id', $run->id)->update([
            'status' => $status, 'reason' => mb_substr($reason, 0, 255), 'finished_at' => Utc::ms(Utc::now()),
            'claimed_by' => null, 'lease_expires_at' => null, 'updated_at' => Utc::str(Utc::now()),
        ]);
    }

    /** Still ours and still running? False when a person cancelled it or the lease ran out and another worker holds it. */
    private function stillMine(object $run): bool
    {
        $row = DB::table(Tables::RUN)->where('id', $run->id)->first(['status', 'claimed_by']);

        return $row !== null && $row->status === Status::RUN_RUNNING && $row->claimed_by === $this->worker;
    }

    private function refreshLease(object $run): void
    {
        DB::table(Tables::RUN)->where('id', $run->id)->where('claimed_by', $this->worker)
            ->update(['lease_expires_at' => Utc::str(Utc::now()->addSeconds((int) config('automation.tick.lease_seconds', 300)))]);
    }

    // ─── context ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * What a condition may name and a `{{word}}` may use: the facts the trigger supplied, plus the engine's own (now, today, the two names).
     *
     * @return array<string, mixed>
     */
    private function facts(object $run, object $automation): array
    {
        $stored = json_decode((string) $run->context, true);
        $facts = is_array($stored['facts'] ?? null) ? $stored['facts'] : [];
        $now = Utc::now();
        $zone = (string) (app(TenantSettings::class)->get((int) $run->sub_institute_id, 'org.timezone') ?: config('automation.schedule.fallback_timezone', 'Asia/Kolkata'));
        try {
            $today = $now->setTimezone($zone)->format('Y-m-d');
        } catch (Throwable) {
            $today = $now->format('Y-m-d');
        }

        $names = DB::table('tbluser')->whereIn('id', array_filter([(int) $automation->owner_user_id, (int) ($run->subject_user_id ?? 0)]))->get(['id', 'first_name', 'last_name'])
            ->mapWithKeys(fn ($u) => [(int) $u->id => trim(trim((string) $u->first_name) . ' ' . trim((string) $u->last_name))]);

        return $facts + [
            'now' => Utc::str($now),
            'scheduled_for' => $run->scheduled_for,
            'today' => $today,
            'owner_name' => $names[(int) $automation->owner_user_id] ?? '',
            'subject_name' => $names[(int) ($run->subject_user_id ?? 0)] ?? '',
        ];
    }

    /** @param  array<string, mixed>  $facts */
    private function context(object $run, object $automation, string $stepKey, array $facts): ActionContext
    {
        return new ActionContext(
            tenantId: (int) $run->sub_institute_id,
            automationId: (int) $run->automation_id,
            runId: (int) $run->id,
            stepKey: $stepKey,
            idempotencyKey: sha1($run->sub_institute_id . '|' . $run->automation_id . '|' . $run->id . '|' . $stepKey),
            runAsUserId: (int) $automation->owner_user_id,
            subjectUserId: $run->subject_user_id === null ? null : (int) $run->subject_user_id,
            scopeType: (string) $automation->scope_type,
            scopeRef: (int) $automation->scope_ref,
            facts: $facts,
            now: Utc::now(),
            targets: new TargetResolver((int) config('automation.limits.max_people_per_step', 500)),
        );
    }

    /**
     * The step's params with `{{words}}` filled in (text params only), so one workflow can say "Welcome {{subject_name}}".
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $facts
     * @return array<string, mixed>
     */
    private function render(array $params, ActionDef $action, array $facts): array
    {
        foreach ($params as $key => $value) {
            $def = $action->param((string) $key);
            if ($def !== null && in_array($def->type, ['string', 'text'], true) && is_string($value)) {
                $params[$key] = Template::render($value, $facts);
            }
        }

        return $params;
    }

    // ─── retries ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** A failure that may pass on its own: the action said so, or the database was busy (deadlock, lock wait, lost connection). */
    private function transient(Throwable $e): bool
    {
        if ($e instanceof RetryableActionException) {
            return true;
        }
        if ($e instanceof QueryException) {
            return in_array((string) ($e->errorInfo[1] ?? ''), ['1213', '1205', '2006', '2013'], true) || (string) ($e->errorInfo[0] ?? '') === '40001';
        }

        return false;
    }

    private function backoffMinutes(int $attempt): int
    {
        $steps = (array) config('automation.retry_backoff_minutes', [2, 10, 60]);

        return (int) ($steps[min($attempt, count($steps)) - 1] ?? 60);
    }
}
