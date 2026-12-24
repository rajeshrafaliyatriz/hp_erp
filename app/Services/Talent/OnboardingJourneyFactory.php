<?php

namespace App\Services\Talent;

use App\Domain\MasterSetup\TenantClock;
use App\Http\Controllers\Api\Onboarding\Concerns\ResolvesOnboardingContext;
use App\Models\Onboarding\OnboardingJourney;
use App\Services\Events\EventRecorder;
use App\Services\People\ProbationNoticePolicy;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * The ONE way an onboarding journey is created.
 *
 * ── WHY THIS EXISTS ─────────────────────────────────────────────────────────
 *
 * Journey creation lived as a private method on OnboardingJourneyController, so
 * the only way to start a journey was for a human to open a dialog. Accepting an
 * offer emits `employee.hired`, and that event had NO CONSUMER at all - the
 * catalogue says so in writing (EventCatalogue: verdict DEFERRED, "Its only
 * declared consumer, OnboardingLauncher, was never written").
 *
 * So the chain Recruitment -> Onboarding was severed at exactly one joint: the
 * hire happened, the event was recorded, and nobody read it. A recruiter
 * accepted an offer, then walked to another screen and re-selected the same
 * offer from a dropdown to start onboarding. On the candidate self-service path
 * - where they accept their own offer through a magic link - there is no
 * operator on a screen at all, so nothing started until somebody noticed.
 *
 * Two callers now share this: the controller (a person choosing an offer) and
 * OnboardingLauncher (the reactor, automatically on hire). Extracted rather than
 * duplicated for the reason EmployeeFactory exists - the audit found four
 * writers of employee rows that had drifted apart, and this is the same shape.
 */
class OnboardingJourneyFactory
{
    // nextJourneyCode(), logOnboardingActivity() and DEFAULT_STAGES already live
    // in this trait, so nothing had to move to make them reachable here.
    use ResolvesOnboardingContext;

    /** How long one caller may hold an offer's lock while it checks for a journey and makes it: far longer than the work takes, so a crashed caller cannot block the offer for long. */
    private const LOCK_SECONDS = 60;

    /** How long a caller waits for another caller who is making the same offer's journey right now. */
    private const LOCK_WAIT_SECONDS = 20;

    public function __construct(private EventRecorder $events)
    {
    }

    /**
     * Create a journey and seed its stages. Returns the journey.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function create(int $tenant, ?int $actorId, array $attributes): OnboardingJourney
    {
        $seedStages = $attributes['seed_stages'] ?? true;
        unset($attributes['seed_stages']);

        // Master Setup > Probation and notice: a journey with a joining date and no typed probation end is given the organisation's probation length (nothing when none is set).
        $attributes = $this->withProbationDefault($tenant, $attributes);

        $journey = DB::transaction(function () use ($tenant, $actorId, $attributes, $seedStages) {
            $journey = OnboardingJourney::create(array_merge($attributes, [
                'sub_institute_id'    => $tenant,
                'journey_code'        => $this->nextJourneyCode($tenant),
                'stage'               => $attributes['stage'] ?? 'preboarding',
                'status'              => $attributes['status'] ?? 'not-started',
                'confirmation_status' => 'pending',
                'created_by'          => $actorId,
                'updated_by'          => $actorId,
            ]));

            if ($seedStages) {
                $this->seedStages($journey, $actorId);
                $this->seedTasks($journey, $actorId);
            }

            $this->logOnboardingActivity(
                $tenant,
                $actorId,
                'created_journey',
                'started onboarding journey ' . $journey->journey_code,
                'journey',
                $journey->id,
                $journey->candidate_name,
                null,
                $journey->id
            );

            /*
             * STARTING A JOURNEY NOW TELLS THE REST OF THE SYSTEM.
             *
             * It emitted nothing at all, so onboarding was the end of the chain:
             * whatever should follow a person's induction - a first-week task
             * list, a manager notification, a buddy assignment - had no way to
             * know it had begun. The activity log above is a human-readable
             * trail on ONE screen; it is not an event and nothing consumes it.
             *
             * `employee_id` is included and may be null. A journey started from
             * an accepted offer is born attached to the person; one typed in
             * ahead of acceptance is not, and a consumer needs to be able to
             * tell those apart rather than guess.
             *
             * No consumer exists yet - deliberately. The event is recorded so
             * the fact is on the record from today; a reactor added later can
             * replay it. Writing the consumer first is how `employee.hired`
             * ended up emitted-and-ignored for months (F-77).
             */
            $this->events->record(
                'onboarding.journey_started',
                $tenant,
                'onboarding_journey',
                (int) $journey->id,
                $actorId,
                [
                    'journey_code'  => $journey->journey_code,
                    'employee_id'   => $journey->employee_id ? (int) $journey->employee_id : null,
                    'offer_id'      => $journey->offer_id ? (int) $journey->offer_id : null,
                    'department_id' => $journey->department_id ? (int) $journey->department_id : null,
                    'position'      => $journey->position,
                    'joining_date'  => optional($journey->joining_date)->toDateString(),
                ]
            );

            return $journey;
        });

        /*
         * WHO OWNS EACH TASK, AND WHERE IT IS DONE (finish run of 24 Dec 2026, decision D1).
         *
         * The journey is committed; only now does each seeded task get its owner by kind (IT head, the new person's manager, the HR person who started the journey) and, with an
         * owner, a task in Task Management for that person. It is AFTER the commit and inside a catch-all on purpose: nothing in Task Management can fail a hire's journey, and a task
         * whose owner or task could not be made simply stays unowned, as every task was until today (OnboardingTaskLinker::backfill picks it up later). It does nothing at all on a
         * host that has not got the `task_id` column yet.
         */
        if ($seedStages) {
            app(OnboardingTaskLinker::class)->linkJourney($journey, $actorId);
        }

        return $journey;
    }

    /**
     * Master Setup > Probation and notice: the probation of a journey that has a joining date and NO probation end typed.
     *
     * The probation START is the joining date (unless one was typed) and the END comes from `ProbationNoticePolicy`, for the journey's person: `employee_id` (a tbluser id of this
     * organisation) when the journey has one, otherwise the organisation's own version. The policy is read for TODAY (the organisation's day), the day the journey is made: a change
     * that starts next month does not alter a journey made this month.
     *
     * Nothing is filled when the organisation has set no probation length (the default), when the joining date is missing or unreadable, or when HR typed an end: a typed date always
     * wins, and this is then exactly what the journey did before. A start that HR typed without an end is kept, and the end counts from it.
     *
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    public function withProbationDefault(int $tenant, array $attributes): array
    {
        if (!empty($attributes['probation_end']) || empty($attributes['joining_date'])) {
            return $attributes;
        }

        $joining = self::dayOf($attributes['joining_date']);
        $start = empty($attributes['probation_start']) ? $joining : self::dayOf($attributes['probation_start']);
        if ($joining === null || $start === null) {
            return $attributes;
        }

        try {
            $policy = app(ProbationNoticePolicy::class)->forPerson(
                $tenant,
                !empty($attributes['employee_id']) ? (int) $attributes['employee_id'] : null,
                TenantClock::today($tenant)
            );
        } catch (QueryException $e) {
            // A host whose Master Setup tables are not as expected must not stop a hire from being onboarded: the journey is made as it always was, and the problem is reported.
            report($e);

            return $attributes;
        }

        $end = ProbationNoticePolicy::probationEnd($start, $policy['probation_months']);
        if ($end === null) {
            return $attributes;
        }

        if (empty($attributes['probation_start'])) {
            $attributes['probation_start'] = $start;
        }
        $attributes['probation_end'] = $end;

        return $attributes;
    }

    /** A date a caller passed (text or a date object) as `Y-m-d`, or null when it is not a date. */
    private static function dayOf(mixed $value): ?string
    {
        try {
            return $value instanceof \DateTimeInterface ? $value->format('Y-m-d') : CarbonImmutable::parse((string) $value)->toDateString();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Start a journey from an accepted offer, or return the one that exists.
     *
     * ── IDEMPOTENT ON PURPOSE ───────────────────────────────────────────────
     *
     * Two callers can reach this for the same offer: the reactor when
     * `employee.hired` is delivered, and a recruiter who did not know that had
     * already happened. Returning the existing journey rather than refusing (or
     * creating a second) is what lets both paths coexist without either needing
     * to know about the other.
     *
     * @return array{journey: ?OnboardingJourney, created: bool, reason: ?string}
     */
    public function fromOffer(object $offer, int $tenant, ?int $actorId): array
    {
        /*
         * ONE CALLER AT A TIME PER OFFER, AND THAT IS WHAT MAKES "IDEMPOTENT" TRUE.
         *
         * Looking for a journey and then making one are two steps, and nothing in the database forbids a second journey for the same offer (the journeys table has no unique key
         * on it, and a deleted journey must not block a new one, which a plain unique key could not say on the oldest host). Two callers who arrive at the same moment would both
         * find none and both make one. That is not a thought experiment: the reactor (`events:react`, every ten minutes) and the workflow step (`automations:tick`, every minute)
         * meet every tenth minute, and measured on the real database with six callers at once, every offer ended with six journeys.
         *
         * So making one is done under a lock that is shared by every process (the database cache), one per offer, and the check is made AGAIN inside it. A caller who finds the
         * journey already there never touches the lock; a caller who must make it takes the lock, and one who arrives meanwhile waits, then finds that journey and says
         * `already_exists`. A caller that cannot get the lock in time throws a RuntimeException that says why: the reactor writes it to its ledger as `failed`, a workflow run
         * retries the step, and nothing is ever made twice.
         */
        // The common case needs no lock at all: the journey is already there (a repeat, a retry, the other caller got there first), so there is nothing to make and nothing to protect.
        $already = $this->journeyOf($tenant, (int) $offer->id);
        if ($already !== null) {
            return $already;
        }

        try {
            return Cache::lock(self::journeyLockKey($tenant, (int) $offer->id), self::LOCK_SECONDS)->block($this->lockWaitSeconds(), fn () => $this->startOnce($offer, $tenant, $actorId));
        } catch (LockTimeoutException) {
            throw new OnboardingBusyException('Another process is starting the onboarding of offer ' . (int) $offer->id . ' at this moment; this attempt waited for it and gave up, and the other process makes the journey.');
        }
    }

    /** The lock one caller holds while it looks for the journey of an offer and makes it. One key for one organisation and one offer, the same for every caller. */
    public static function journeyLockKey(int $tenant, int $offerId): string
    {
        return 'onboarding:journey:' . $tenant . ':' . $offerId;
    }

    /** Seconds a caller waits for the lock; a test makes it 0 to see the refusal without waiting. */
    protected function lockWaitSeconds(): int
    {
        return self::LOCK_WAIT_SECONDS;
    }

    /** The journey an offer already has, in the shape `fromOffer` answers with, or null when it has none (a deleted journey does not count). @return ?array{journey: ?OnboardingJourney, created: bool, reason: ?string} */
    protected function journeyOf(int $tenant, int $offerId): ?array
    {
        $existing = DB::table('talent_onboarding_journeys')
            ->where('sub_institute_id', $tenant)
            ->where('offer_id', $offerId)
            ->whereNull('deleted_at')
            ->first(['id']);

        if (!$existing) {
            return null;
        }

        return [
            'journey' => OnboardingJourney::find($existing->id),
            'created' => false,
            'reason'  => 'already_exists',
        ];
    }

    /** What `fromOffer` does under the lock: look AGAIN for the offer's journey (another caller may have made it while this one waited), and make it when there is none. @return array{journey: ?OnboardingJourney, created: bool, reason: ?string} */
    private function startOnce(object $offer, int $tenant, ?int $actorId): array
    {
        $already = $this->journeyOf($tenant, (int) $offer->id);
        if ($already !== null) {
            return $already;
        }

        /*
         * If accepting the offer already created the employee, link them now.
         *
         * It matters beyond tidiness: probation confirmation mirrors onto
         * tbluser and a termination opens an exit case, and BOTH are skipped
         * when employee_id is null. A journey with no employee is a journey
         * whose outcome goes nowhere.
         */
        $acceptedEmployeeId = DB::table('talent_offer_acceptances')
            ->where('offer_id', $offer->id)
            ->where('sub_institute_id', $tenant)
            ->where('decision', 'accepted')
            ->whereNull('deleted_at')
            ->value('accepted_employee_id');

        $name = trim(($offer->first_name ?? '') . ' ' . ($offer->last_name ?? ''));

        // What the journey says about WHERE and UNDER WHOM comes from the requisition and the employee record, not from the candidate's own details (21 Dec 2026).
        $posting = !empty($offer->job_id)
            ? DB::table('talent_job_postings')->where('id', (int) $offer->job_id)->where('sub_institute_id', $tenant)->first()
            : null;

        $journey = $this->create($tenant, $actorId, [
            'employee_id'     => $acceptedEmployeeId ? (int) $acceptedEmployeeId : null,
            'offer_id'        => (int) $offer->id,
            'application_id'  => $offer->application_id ? (int) $offer->application_id : null,
            'candidate_name'  => $name !== '' ? $name : 'Candidate #' . ($offer->application_id ?? $offer->id),
            'candidate_email' => $offer->email ?? null,
            'candidate_phone' => $offer->mobile ?? null,
            'position'        => $offer->position ?? null,
            // The place the person will WORK (the requisition's location), not where they live today: a candidate's current city is not an office, and on the profile card
            // it used to override the employee's real centre.
            'location'        => !empty($posting->location) ? $posting->location : null,
            'department_id'   => !empty($offer->department_id) ? (int) $offer->department_id : null,
            'joining_date'    => $offer->start_date ?? null,
            'manager_id'      => $this->managerFor($offer, $tenant, $acceptedEmployeeId ? (int) $acceptedEmployeeId : null, $posting),
        ]);

        return ['journey' => $journey, 'created' => true, 'reason' => null];
    }

    /**
     * Who the new person reports to: the person the offer named; else whoever the Employee Directory (the master) already says, once the employee exists; else the hiring
     * manager chosen on the requisition. Only a live person of THIS organisation, and none otherwise - an empty manager is visibly missing and can be set by hand.
     */
    public function managerFor(object $offer, int $tenant, ?int $employeeId, ?object $posting): ?int
    {
        // The offer's own choice is used as it always was: the offer form validated it when HR picked it, and nothing here second-guesses a person HR named.
        if (!empty($offer->reportmanager)) {
            return (int) $offer->reportmanager;
        }

        // The fall-backs are re-checked: they come from a record that may have been edited since, and another organisation's person must never become a reporting line.
        $fallbacks = [];
        if ($employeeId) {
            $fallbacks[] = (int) DB::table('tbluser')->where('id', $employeeId)->where('sub_institute_id', $tenant)->value('reporting_manager_id');
        }
        $fallbacks[] = (int) ($posting->hiring_manager_id ?? 0);

        foreach ($fallbacks as $id) {
            if ($id > 0 && DB::table('tbluser')->where('id', $id)->where('sub_institute_id', $tenant)->exists()) {
                return $id;
            }
        }

        return null;
    }

    /**
     * The offer a hire came from, in the shape `fromOffer` takes: the offer row joined to its application OF THE SAME ORGANISATION, with the department the hire carried; or
     * null when this organisation has no such offer.
     *
     * This is the lookup the reactor (App\Services\Events\OnboardingLauncher) made inline. It lives here so that the reactor and the workflow step
     * `talent.start_onboarding` (through `fromHire`) read a hire's offer in exactly the same way. Another organisation's offer does not exist for this hire, and another
     * organisation's candidate is never joined to it.
     *
     * `$departmentId` is whatever the hire event carried, untouched (a number, a number written as text, or nothing): `fromOffer` decides what counts as a department.
     */
    public function findOfferForHire(int $tenant, int $offerId, mixed $departmentId): ?object
    {
        $offer = DB::table('talent_offers as o')
            ->leftJoin('talent_job_applications as a', function ($join) use ($tenant) {
                $join->on('a.id', '=', 'o.application_id')->where('a.sub_institute_id', '=', $tenant);
            })
            ->where('o.id', $offerId)
            ->where('o.sub_institute_id', $tenant)
            ->first([
                'o.id', 'o.application_id', 'o.job_id', 'o.position', 'o.start_date', 'o.reportmanager',
                'a.first_name', 'a.last_name', 'a.email', 'a.mobile', 'a.current_location',
            ]);

        if (!$offer) {
            return null;
        }

        // The department is on the hire, not the offer - EmployeeFactory resolves
        // it while creating the employee, so the event carries the resolved value.
        $offer->department_id = $departmentId;

        return $offer;
    }

    /**
     * Start the onboarding of a person who has just been hired, from the offer they accepted: what the workflow step `talent.start_onboarding` does. It is the reactor's
     * work (lookup, then `fromOffer`) as one call that SAYS what happened instead of writing a delivery ledger, because a workflow step has no ledger row of this kind.
     *
     * The actor is NULL, meaning SYSTEM, exactly as when the reactor does it: nobody pressed a button, the hire did this. Safe to call twice, and safe beside the reactor:
     * `fromOffer` never makes a second journey for one offer.
     *
     * @return array{outcome: 'created'|'exists'|'no_offer'|'offer_not_found', journey: ?OnboardingJourney, reason: ?string}
     *         `no_offer`: the hire had no accepted offer (a person added directly); `offer_not_found`: this organisation has no such offer; `exists`: a journey already
     *         existed for the offer (`reason` is `fromOffer`'s word for it)
     */
    public function fromHire(int $tenant, int $offerId, mixed $departmentId = null): array
    {
        if ($offerId <= 0) {
            return ['outcome' => 'no_offer', 'journey' => null, 'reason' => null];
        }

        $offer = $this->findOfferForHire($tenant, $offerId, $departmentId);
        if ($offer === null) {
            return ['outcome' => 'offer_not_found', 'journey' => null, 'reason' => null];
        }

        $result = $this->fromOffer($offer, $tenant, null);

        return ['outcome' => $result['created'] ? 'created' : 'exists', 'journey' => $result['journey'], 'reason' => $result['reason']];
    }

    /**
     * The onboarding checklist, grouped by workstream.
     *
     * ── THE ONE MISSING PIECE ───────────────────────────────────────────────
     *
     * Everything downstream of this was already built: `category` on the task
     * doubles as the workstream key, `GET /api/onboarding/workstreams` rolls it
     * up with a derived status, and the Preboarding tab renders all five cards
     * and uses them as filters. Nothing ever wrote a task, so every card read
     * "No tasks yet / Not Started" on every journey in every organisation - a
     * feature that looked present and did nothing.
     *
     * This is deliberately the same shape OFFBOARDING already uses:
     * OffboardingCaseFactory::DEFAULT_CLEARANCE_TASKS is applied to every new
     * exit case. The exit door had a default IT/Finance/HR checklist and the
     * entry door had none.
     *
     * ── DUE DATES ARE OFFSETS, AND MAY BE NULL ─────────────────────────────
     *
     * Anchored to `joining_date`, negative before / positive after, which is the
     * model SuccessFactors uses. A journey with NO joining date gets NULL due
     * dates rather than offsets from today: an invented deadline shows red on a
     * dashboard for a reason nobody can trace, and "no date yet" is the truth.
     */
    private function seedTasks(OnboardingJourney $journey, ?int $actorId): void
    {
        $joining = $journey->joining_date;
        $now = now();
        $rows = [];

        foreach (self::ONBOARDING_TASK_TEMPLATE as $index => $task) {
            $rows[] = [
                'journey_id'       => $journey->id,
                'sub_institute_id' => $journey->sub_institute_id,
                'title'            => $task['title'],
                'category'         => $task['category'],
                /*
                 * Seeded with NO owner, and the label says which team is accountable. The owner is set right after the journey is committed, by OnboardingTaskLinker (24 Dec
                 * 2026, D1): an IT task goes to the head of the IT department, a task for the new person's manager to that manager, every other task to the HR person who started
                 * the journey, and each owned task also becomes a Task Management task for that person. Where no such person can be found the task stays unowned - what every
                 * task was before - and HR completes it.
                 */
                'owner_id'         => null,
                'owner_label'      => $task['owner_label'],
                'due_date'         => $joining
                    ? $joining->copy()->addDays($task['day_offset'])->toDateString()
                    : null,
                'status'           => 'pending',
                'sort_order'       => $index,
                'created_by'       => $actorId,
                'updated_by'       => $actorId,
                'created_at'       => $now,
                'updated_at'       => $now,
            ];
        }

        DB::table('talent_onboarding_tasks')->insert($rows);
    }

    /**
     * The seven default steps, anchored to whatever dates the journey knows.
     *
     * Only stages the journey actually has a date for get one - the rest are left
     * blank for HR to fill in, rather than being back-filled with invented offsets.
     */
    private function seedStages(OnboardingJourney $journey, ?int $actorId): void
    {
        $joining = $journey->joining_date;
        $now = now();
        $rows = [];

        foreach (self::DEFAULT_STAGES as $index => $stage) {
            [$start, $end] = match ($stage['stage_key']) {
                'offer_accepted'   => [optional($journey->created_at)->toDateString() ?? $now->toDateString(), null],
                'preboarding'      => [optional($journey->created_at)->toDateString() ?? $now->toDateString(), optional($joining)->toDateString()],
                'first_day'        => [optional($joining)->toDateString(), optional($joining)->toDateString()],
                'probation'        => [optional($journey->probation_start)->toDateString(), optional($journey->probation_end)->toDateString()],
                'confirmation'     => [optional($journey->probation_end)->toDateString(), null],
                default            => [null, null],
            };

            $rows[] = [
                'journey_id'       => $journey->id,
                'sub_institute_id' => $journey->sub_institute_id,
                'stage_key'        => $stage['stage_key'],
                'title'            => $stage['title'],
                'start_date'       => $start,
                'end_date'         => $end,
                'status'           => $stage['stage_key'] === 'offer_accepted' ? 'completed' : 'pending',
                'completed_at'     => $stage['stage_key'] === 'offer_accepted' ? $now : null,
                'sort_order'       => $index,
                'created_by'       => $actorId,
                'updated_by'       => $actorId,
                'created_at'       => $now,
                'updated_at'       => $now,
            ];
        }

        DB::table('talent_onboarding_journey_stages')->insert($rows);
    }
}
