<?php

namespace App\Services\Talent;

use App\Domain\EmployeeRecord\RecordSchema;
use App\Services\Events\EventRecorder;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use WeakReference;

/**
 * THE INTERVIEWER IS TOLD (Talent interviewer programme, wave 3, 26 Dec 2026, slice S6; plan Pillar 3, "Notices").
 *
 * An EMPLOYEE on a panel gets an in-app notice when they are put on an interview, when it moves, when it is cancelled, when they are taken off it, and a reminder when their scorecard is
 * waiting. This class only RECORDS the event; the notice itself is written later by `events:react` (NotificationDispatcher, which asks RecipientResolver::interviewPanel() who the person is and
 * NotificationComposer for the words), exactly as for the hire and review notices. A guest has no account and is never in here: a guest is e-mailed (InterviewGuestLinks::sendAccessMail).
 *
 *   `talent.interview_panel_notice`   one event per PERSON (payload: interview, application, participant, job title, date, time, and `change` = assigned | rescheduled | cancelled | removed)
 *   `talent.interview_feedback_due`   one event per reminder (payload: interview, participant, job title, date, time, how late)
 *
 * The `talent.` prefix is on purpose: Finish9RecruitmentCatalogueTest pins exactly seven `recruitment.*` workflow events, none notified, and that decision stands. The payloads hold ids, the job title
 * of the vacancy and plain words for the day and the time. NEVER a candidate's name, a score, a salary or an e-mail address.
 *
 * THREE RULES THAT MAKE IT SAFE TO CALL FROM A SAVE
 *   1. AFTER THE RESPONSE. `afterSave()` and `cancelled()` do no database work of their own (they read the model that was just saved); they queue what has to be said and it is written when the
 *      application terminates (`app()->terminating()`), which for a web request is AFTER the audit coverage floor has had its turn. An event recorded inside the request would mark the request as
 *      "already audited" and the floor would stay silent: the typed line of a scheduled or cancelled interview would be lost. `flush()` writes the queue at once (a console command or a test).
 *   2. FAIL-OPEN. Nothing here can throw into a save or change what the person is answered: a failure is logged (the class of the error, never the payload) and the schedule is saved all the same.
 *   3. ONCE. Every event carries an idempotency key (the event store has a UNIQUE index on it): interview + person + change + the interview's date and time + the millisecond of the change, so a retry
 *      of the same write is absorbed, while a person who is taken off an interview and put back on it later is told both times, and an interview that moves A -> B -> A -> B is told each move.
 *
 * Who is told what (from what InterviewRoster::sync() reports and what the save changed): a person NEWLY on the panel, or put back on it, is told "assigned"; a person taken off is told "removed";
 * the people who stayed are told "rescheduled" when the start, the end or the length really changed (a date written as `2027-03-12` over a stored `2027-03-12 00:00:00` is not a move); everybody on an
 * interview that was just cancelled is told "cancelled". A person who is on an OLD interview (the roster made their row `waived`) is told nothing, and a person is never told about their own click.
 *
 * A host that has not run the roster migration, or has no event store, does nothing at all.
 */
final class InterviewNotices
{
    public const PANEL_EVENT = 'talent.interview_panel_notice';

    public const DUE_EVENT = 'talent.interview_feedback_due';

    public const ASSIGNED = 'assigned';

    public const RESCHEDULED = 'rescheduled';

    public const CANCELLED = 'cancelled';

    public const REMOVED = 'removed';

    public const CHANGES = [self::ASSIGNED, self::RESCHEDULED, self::CANCELLED, self::REMOVED];

    /** The event row was written. */
    public const RECORDED = 'recorded';

    /** The same event (same key) was already there: nothing was written, and nobody will be told twice. */
    public const DUPLICATE = 'duplicate';

    /** The event could not be written (logged). */
    public const FAILED = 'failed';

    /** The in-app words of the event are not installed (migration 2027_02_04_140000): nothing was written, because nobody could be told. */
    public const NO_TEMPLATE = 'no_template';

    /** What `afterSave()` and `cancelled()` have promised to write when the application terminates. @var list<array<string, mixed>> */
    private static array $queue = [];

    /** The application the queue belongs to: a new one (a test) starts with an empty queue, so nothing of an earlier one can leak into it. */
    private static ?WeakReference $owner = null;

    /** Can this host record and deliver these notices? It needs the roster table (who is on the panel) and the event store. */
    public static function ready(): bool
    {
        return InterviewRoster::tracked() && RecordSchema::hasTable('g2g_event') && RecordSchema::hasTable(InterviewRoster::TABLE);
    }

    /** Is there an active in-app template (English) for this event type? A missing table is "not ready". Never throws. */
    public static function templateReady(string $type): bool
    {
        try {
            return RecordSchema::hasTable('g2g_notification_template')
                && DB::table('g2g_notification_template')->where('event_type', $type)->where('channel', 'inapp')->where('locale', 'en')->where('is_active', true)->exists();
        } catch (\Throwable) {
            return false;
        }
    }

    // ---- what a save says ----------------------------------------------------------------------------------------------------------------------------------------

    /**
     * Called by the schedule model's write-through hook right after `InterviewRoster::sync()`. `$roster` is what sync() answered (null when it could not run). Never throws.
     *
     * @param  array<string, mixed>|null  $roster
     */
    public static function afterSave(object $schedule, ?array $roster): void
    {
        try {
            if ($roster === null || ! self::ready()) {
                return;
            }

            $attributes = method_exists($schedule, 'getAttributes') ? $schedule->getAttributes() : get_object_vars($schedule);
            $id = (int) ($attributes['id'] ?? 0);
            $tenant = (int) ($attributes['sub_institute_id'] ?? 0);

            if ($id <= 0 || $tenant <= 0) {
                return;
            }

            $isNew = (bool) ($schedule->wasRecentlyCreated ?? false);
            $isCancelled = InterviewRoster::statusKey($attributes['status'] ?? null) === InterviewRoster::CANCELLED;
            $becameCancelled = $isCancelled && ! $isNew && self::wasChanged($schedule, 'status');

            // an edit of an interview that is already cancelled (or one made cancelled) tells nobody anything
            if ($isCancelled && ! $becameCancelled) {
                return;
            }

            $added = self::ids($roster['added_users'] ?? []);
            $restored = self::ids($roster['restored_users'] ?? []);
            $removed = self::ids($roster['removed_users'] ?? []);
            $waived = self::ids($roster['waived_users'] ?? []);
            $moved = ! $becameCancelled && ! $isNew && self::startMoved($schedule, $tenant);

            if (! $becameCancelled && ! $moved && $added === [] && $restored === [] && $removed === []) {
                return;
            }

            self::defer([
                'tenant' => $tenant, 'interview' => $id, 'cancelled' => $becameCancelled, 'moved' => $moved,
                'added' => $added, 'restored' => $restored, 'removed' => $removed, 'waived' => $waived,
                'actor' => self::actorOf($attributes, $isNew), 'epoch' => self::epoch(),
            ]);
        } catch (\Throwable $e) {
            self::lost($e, 'afterSave');
        }
    }

    /**
     * An interview was cancelled by the explicit route (talent_interviewschedulescontroller::cancel changes the status with a raw query, so no model hook saw it). Everybody who is on the panel
     * is told when the application terminates. Never throws.
     */
    public static function cancelled(object $interview, int $tenant, ?int $actor): void
    {
        try {
            $id = (int) ($interview->id ?? 0);

            if ($id <= 0 || $tenant <= 0 || ! self::ready()) {
                return;
            }

            self::defer([
                'tenant' => $tenant, 'interview' => $id, 'cancelled' => true, 'moved' => false,
                'added' => [], 'restored' => [], 'removed' => [], 'waived' => [],
                'actor' => $actor !== null && $actor > 0 ? $actor : null, 'epoch' => self::epoch(),
            ]);
        } catch (\Throwable $e) {
            self::lost($e, 'cancelled');
        }
    }

    /**
     * Write everything that was queued, now. The application calls this when it terminates (after the response and after the audit floor); a console command or a test calls it by hand.
     * Each job is taken off the queue before it runs, so a second call writes nothing twice. Never throws.
     */
    public static function flush(): void
    {
        while (self::$queue !== []) {
            $job = array_shift(self::$queue);

            try {
                self::run($job);
            } catch (\Throwable $e) {
                self::lost($e, 'flush');
            }
        }
    }

    /** Forget what was queued without writing it (a test). */
    public static function forgetQueued(): void
    {
        self::$queue = [];
        self::$owner = null;
    }

    /** How many jobs wait for the application to terminate. */
    public static function queued(): int
    {
        return count(self::$queue);
    }

    // ---- the reminder -------------------------------------------------------------------------------------------------------------------------------------------

    /**
     * Record `talent.interview_feedback_due` for ONE employee. `$key` says which reminder it is, so asking twice for the same one writes one event (the sweep uses the reminder's number, HR's
     * button a six-hour bucket). Returns RECORDED, DUPLICATE or FAILED; never throws.
     *
     * @param  object|array<string, mixed>  $schedule  the interview's columns (id, applicant_id, job_id, interview_date, time, duration)
     */
    public static function feedbackDue(object|array $schedule, object $participant, int $tenant, string $key, ?int $actor = null): string
    {
        try {
            $row = (object) (is_array($schedule) ? $schedule : (method_exists($schedule, 'getAttributes') ? $schedule->getAttributes() : get_object_vars($schedule)));
            $interviewId = (int) ($row->id ?? 0);

            if ($interviewId <= 0 || (int) ($participant->id ?? 0) <= 0 || ! self::ready()) {
                return self::FAILED;
            }

            $window = InterviewClock::window($row, $tenant);
            $hours = $window === null ? 0 : max(0, (int) floor($window['end']->diffInSeconds(CarbonImmutable::now(), false) / 3600));
            $payload = self::facts($row, $tenant) + [
                'participant_id' => (int) $participant->id,
                'late_hours' => $hours,
                'ended_label' => self::agoWords($hours),
                'reminder_no' => (int) ($participant->reminders_sent ?? 0) + 1,
            ];

            return self::record(self::DUE_EVENT, $tenant, $interviewId, $actor, $payload, self::DUE_EVENT . ':' . $key);
        } catch (\Throwable $e) {
            self::lost($e, 'feedbackDue');

            return self::FAILED;
        }
    }

    // ---- the words ---------------------------------------------------------------------------------------------------------------------------------------------

    /**
     * The headline and the sentence of a panel notice, in plain words (no exclamation mark). The in-app template is the frame `{payload.headline}` / `{payload.message}`: the composer has no
     * conditionals, and the four notices read differently, so the sentence is made here, in one place, and a test pins each.
     *
     * @param  array<string, mixed>  $facts  the output of facts()
     * @return array{headline: string, message: string}
     */
    public static function words(string $change, array $facts): array
    {
        $job = trim((string) ($facts['job_title'] ?? '')) !== '' ? trim((string) $facts['job_title']) : 'a vacancy';
        $day = (string) ($facts['date_label'] ?? '');
        $time = (string) ($facts['time_label'] ?? '');
        $at = $day === '' ? '' : ($time === '' ? $day : $day . ' at ' . $time);
        $on = $at === '' ? '(no date is set yet)' : 'on ' . $at;

        return match ($change) {
            self::ASSIGNED => ['headline' => 'You have been added to an interview', 'message' => "You have been added to an interview for {$job} {$on}. Open My interviews."],
            self::RESCHEDULED => [
                'headline' => 'An interview has moved',
                'message' => $at === '' ? "Your interview for {$job} has moved. It has no date yet." : "Your interview for {$job} has moved to {$at}.",
            ],
            self::CANCELLED => ['headline' => 'An interview was cancelled', 'message' => "Your interview for {$job} {$on} was cancelled."],
            self::REMOVED => ['headline' => 'You were taken off an interview', 'message' => "You have been taken off the interview for {$job} {$on}."],
            default => ['headline' => 'An interview has changed', 'message' => "Your interview for {$job} has changed. Open My interviews."],
        };
    }

    /**
     * What an event of this interview says about it: ids, the vacancy's title and the day and time in plain words ("12 Mar 2027", "10:30 am"). Never a candidate, a score or an address.
     *
     * @param  object  $schedule  a row with `id`, `applicant_id`, `job_id`, `interview_date`, `time`
     * @return array{interview_id: int, application_id: int|null, job_title: string, date: string|null, time: string|null, date_label: string|null, time_label: string|null}
     */
    public static function facts(object $schedule, int $tenant): array
    {
        $day = InterviewRoster::day($schedule->interview_date ?? null);
        $time = InterviewClock::time($schedule->time ?? null);
        $application = is_numeric($schedule->applicant_id ?? null) ? (int) $schedule->applicant_id : null;

        return [
            'interview_id' => (int) ($schedule->id ?? 0),
            'application_id' => $application !== null && $application > 0 ? $application : null,
            'job_title' => self::jobTitle($tenant, $schedule->job_id ?? null, $application),
            'date' => $day,
            'time' => $time,
            'date_label' => $day === null ? null : CarbonImmutable::parse($day)->format('j M Y'),
            'time_label' => $time === null ? null : self::clockWords($time),
        ];
    }

    /** "10:30" -> "10:30 am", "14:05" -> "2:05 pm" (the words My interviews uses). */
    public static function clockWords(string $time): string
    {
        [$hour, $minute] = array_map('intval', explode(':', $time) + [0, 0]);

        return sprintf('%d:%02d %s', $hour % 12 === 0 ? 12 : $hour % 12, $minute, $hour >= 12 ? 'pm' : 'am');
    }

    /** "less than an hour ago", "1 hour ago", "5 hours ago", "2 days ago". */
    public static function agoWords(int $hours): string
    {
        if ($hours < 1) {
            return 'less than an hour ago';
        }

        if ($hours < 48) {
            return $hours === 1 ? '1 hour ago' : $hours . ' hours ago';
        }

        return intdiv($hours, 24) . ' days ago';
    }

    // ---- the work -----------------------------------------------------------------------------------------------------------------------------------------------

    /** @param  array<string, mixed>  $job */
    private static function run(array $job): void
    {
        if (! self::ready()) {
            return;
        }

        $tenant = (int) $job['tenant'];
        $interviewId = (int) $job['interview'];
        $schedule = InterviewRoster::scheduleRow($interviewId, $tenant);

        if ($schedule === null) {
            return;
        }

        // the employees of this interview as they are NOW (a guest has no user and is never told here)
        $people = DB::table(InterviewRoster::PARTICIPANTS)
            ->where('interview_id', $interviewId)
            ->where('sub_institute_id', $tenant)
            ->whereNotNull('user_id')
            ->get(['id', 'user_id', 'state'])
            ->keyBy(fn (object $row): int => (int) $row->user_id);

        $plan = [];

        if ($job['cancelled']) {
            foreach ($people as $userId => $person) {
                if ($person->state === InterviewRoster::STATE_ACTIVE) {
                    $plan[$userId] = self::CANCELLED;
                }
            }
        } else {
            foreach (array_merge($job['added'], $job['restored']) as $userId) {
                if (($people->get($userId)->state ?? null) === InterviewRoster::STATE_ACTIVE) {
                    $plan[$userId] = self::ASSIGNED;
                }
            }

            foreach ($job['removed'] as $userId) {
                if (($people->get($userId)->state ?? null) === InterviewRoster::STATE_REMOVED) {
                    $plan[$userId] = self::REMOVED;
                }
            }

            if ($job['moved']) {
                $touched = array_merge($job['added'], $job['restored'], $job['removed'], $job['waived']);

                foreach ($people as $userId => $person) {
                    if ($person->state === InterviewRoster::STATE_ACTIVE && ! in_array((int) $userId, $touched, true)) {
                        $plan[(int) $userId] = self::RESCHEDULED;
                    }
                }
            }
        }

        if ($plan === []) {
            return;
        }

        $facts = self::facts($schedule, $tenant);
        $window = InterviewClock::window($schedule, $tenant);
        $stamp = $window === null ? 'undated' : $window['start']->setTimezone('UTC')->format('YmdHi');

        foreach ($plan as $userId => $change) {
            // nobody is told about their own click
            if ($job['actor'] !== null && (int) $userId === (int) $job['actor']) {
                continue;
            }

            $person = $people->get((int) $userId);
            $payload = $facts + ['participant_id' => (int) $person->id, 'change' => $change] + self::words($change, $facts);
            $key = implode(':', [self::PANEL_EVENT, $interviewId, (int) $person->id, $change, $stamp, (int) $job['epoch']]);

            if (self::record(self::PANEL_EVENT, $tenant, $interviewId, $job['actor'], $payload, $key) === self::NO_TEMPLATE) {
                // once for the whole job, not once per person: the words of the notice are not installed, so nobody can be told (a deployment problem, not a person's)
                self::lost(new \RuntimeException('the in-app words of ' . self::PANEL_EVENT . ' are not installed (migration 2027_02_04_140000)'), 'template');

                return;
            }
        }
    }

    /**
     * The one write of an event. A key that is already there is not an error: it means this very notice was recorded before.
     *
     * @param  array<string, mixed>  $payload
     */
    private static function record(string $type, int $tenant, int $interviewId, ?int $actor, array $payload, string $key): string
    {
        // NO WORDS, NO EVENT. The composer writes nothing for an event type that has no active in-app template, and the dispatcher still marks the event delivered (its ledger is permanent): an event
        // recorded before the words are installed would be a notice that silently never arrives, and its key would stop it ever being written again. The sweep treats this as "not sent" (the counters
        // do not move, so the reminder is written once the words are there); HR's button says so. The same rule the PL5 sweeps follow (PlanOverdue::templateReady).
        if (! self::templateReady($type)) {
            return self::NO_TEMPLATE;
        }

        try {
            app(EventRecorder::class)->record($type, $tenant, 'interview_schedule', $interviewId, $actor, $payload, null, mb_substr($key, 0, 190));

            return self::RECORDED;
        } catch (UniqueConstraintViolationException) {
            return self::DUPLICATE;
        } catch (\Throwable $e) {
            self::lost($e, $type);

            return self::FAILED;
        }
    }

    /** @param  array<string, mixed>  $job */
    private static function defer(array $job): void
    {
        $app = app();

        if (self::$owner?->get() !== $app) {
            self::$queue = [];
            self::$owner = WeakReference::create($app);
            $app->terminating(static function (): void {
                self::flush();
            });
        }

        self::$queue[] = $job;
    }

    /**
     * Did the START or the END of the interview really move? The stored date is a DATETIME (`2027-03-12 00:00:00`) and the time a clock text (`10:30:00`); a form sends `2027-03-12` and `10:30`.
     * The model calls that "changed", so the two windows are compared as moments in the organisation's own clock, and only a real difference is a move. Called inside the `saved` hook, where the
     * model still holds the values it was loaded with.
     */
    private static function startMoved(object $schedule, int $tenant): bool
    {
        if (! self::wasChanged($schedule, ['interview_date', 'time', 'duration'])) {
            return false;
        }

        $before = InterviewClock::window([
            'interview_date' => $schedule->getOriginal('interview_date'), 'time' => $schedule->getOriginal('time'), 'duration' => $schedule->getOriginal('duration'),
        ], $tenant);
        $after = InterviewClock::window($schedule, $tenant);

        if ($before === null || $after === null) {
            return $before !== $after;
        }

        return ! ($before['start']->equalTo($after['start']) && $before['end']->equalTo($after['end']));
    }

    /** @param  string|list<string>  $keys */
    private static function wasChanged(object $schedule, string|array $keys): bool
    {
        return method_exists($schedule, 'wasChanged') && $schedule->wasChanged($keys);
    }

    /** The person whose click this was: whoever the controller stamped on the row (`updated_by` for an edit, `created_by` for a new interview). Null when it does not say. */
    private static function actorOf(array $attributes, bool $isNew): ?int
    {
        $actor = (int) ($isNew ? ($attributes['created_by'] ?? 0) : ($attributes['updated_by'] ?? $attributes['created_by'] ?? 0));

        return $actor > 0 ? $actor : null;
    }

    /** The moment of a change, to the millisecond, on the application's clock: what tells one episode of a person's panel from the next (see the idempotency key in the class note). */
    private static function epoch(): int
    {
        return (int) now()->format('Uv');
    }

    /** @return list<int> */
    private static function ids(mixed $value): array
    {
        return is_array($value) ? array_values(array_unique(array_filter(array_map('intval', $value), static fn (int $id): bool => $id > 0))) : [];
    }

    /** The title of the vacancy the interview is for: its own `job_id`, else the application's. A plain word when there is none, so a notice never says "for —". */
    private static function jobTitle(int $tenant, mixed $jobId, ?int $applicationId): string
    {
        $fallback = 'a vacancy';

        try {
            if (! RecordSchema::hasTable('talent_job_postings')) {
                return $fallback;
            }

            $job = is_numeric($jobId) ? (int) $jobId : 0;

            if ($job <= 0 && $applicationId !== null && RecordSchema::hasTable('talent_job_applications')) {
                $job = (int) DB::table('talent_job_applications')->where('id', $applicationId)->where('sub_institute_id', $tenant)->value('job_id');
            }

            $title = $job > 0 ? trim((string) DB::table('talent_job_postings')->where('id', $job)->where('sub_institute_id', $tenant)->value('title')) : '';

            return $title !== '' ? mb_substr($title, 0, 120) : $fallback;
        } catch (\Throwable) {
            return $fallback;
        }
    }

    /** A failure is logged, never shown: the class of the error and the database's own words, never the payload. */
    private static function lost(\Throwable $e, string $where): void
    {
        try {
            Log::warning('interview.notice_not_recorded', ['where' => $where, 'error' => get_class($e) . ': ' . mb_substr((string) ($e->getPrevious()?->getMessage() ?? $e->getMessage()), 0, 200)]);
        } catch (\Throwable) {
            // a logger that fails must not fail a save either
        }
    }
}
