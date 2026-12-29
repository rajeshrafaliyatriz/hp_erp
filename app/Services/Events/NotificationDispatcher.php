<?php

namespace App\Services\Events;

use App\Services\Events\Concerns\DrivesFromEventStore;
use App\Services\Notifications\NotificationSender;
use App\Services\Notifications\RecipientResolver;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * REACTOR — the first one, and as of X-06 the first one that actually SENDS.
 * (`05-data-flow-contracts.md` §2.0, kind = R)
 *
 * IMPURE: it sends. Every dispatch is externally visible and cannot be undone by
 * truncating a table, which is the whole reason reactors are a separate category.
 *
 * TWO PROPERTIES THAT DEFINE A REACTOR, both enforced here rather than documented:
 *
 *   1. IT NEVER RUNS ON REPLAY. dispatch() calls ReplayMode::assertNotReplaying()
 *      before anything else, and that THROWS. A rebuild that reaches this line
 *      has a bug worse than the one being fixed.
 *
 *   2. ITS DISPATCH LEDGER IS PERMANENT. Rows in g2g_event_delivery for a reactor
 *      are NEVER cleared by a rebuild - they are the record that a real message
 *      was really sent. Clearing them would make the system willing to send it
 *      again.
 *
 * BOTH ARE NOW LOAD-BEARING RATHER THAN THEORETICAL. Until X-06 this class wrote
 * a log line, so a replay leak would have produced a duplicate log entry. It now
 * writes a person's inbox and, when the email channel is enabled, leaves the
 * building. The guard and the ledger are the only things standing between a
 * rebuild and 386 people being told the same thing twice.
 *
 * ─────────────────────────────────────────────────────────────────────────────
 * SEVEN EVENT TYPES. It was six at X-06 and `certification.issued` came back when
 * X-11 shipped - the deferral had a TRIGGER, and the trigger fired. That is the
 * whole point of writing triggers down.
 *
 * The two still out are in EventCatalogue::NOT_NOTIFIED: one has no recipient that
 * exists in the data, one has no human who does anything.
 * ─────────────────────────────────────────────────────────────────────────────
 */
class NotificationDispatcher
{
    use DrivesFromEventStore;

    public const CONSUMER = 'notification_dispatcher';

    /**
     * Events with a NAMED RECIPIENT and a NAMED ACTION. Kept in one place and
     * cross-checked against RecipientResolver by the smoke suite, so an event
     * cannot be listed here without someone to send it to.
     */
    public const NOTIFIES = [
        'task.rejected',
        'assessment.completed',
        'certification.expiring',
        'development_plan.approved',
        'employee.offboarded',
        'rights.changed',
        // X-11 un-defers this: CertificateIssuer now emits it.
        'certification.issued',

        /*
         * HRIT leave, Sprint 7 (F-128). The module had no events at all before
         * this, so nothing in it had ever told anybody anything: an approver
         * found out a request existed by opening the screen, and an employee
         * found out it had been decided the same way.
         *
         * These three pass the named-recipient test on the strength of Sprint
         * 6's approval chain, and could not have passed it before. This class's
         * rule is that a notification whose only plausible recipient is "the
         * employee's manager" is deferred, because there is no org chart.
         * hrms_leave_approval_steps is not an org chart, but it is something
         * better for this purpose: it names the exact ROLE that must decide THIS
         * request, so the recipient is a stored fact rather than an inference.
         */
        'leave.submitted',
        'leave.decided',
        'leave.escalated',

        /*
         * Capability -> Learning (X-16). Recipients resolved below:
         * `learning.auto_assigned` to the learner (subjectOfEvent, same as
         * certification.issued), `capability.course_gap_flagged` to
         * `capabilityAdmins()` since the only plausible named person - the
         * employee's manager - does not exist in this data (see the class
         * header's measurement on tbluser.reporting_manager_id), and
         * `learning.assignment_due_soon` to the learner again.
         */
        'learning.auto_assigned',
        'capability.course_gap_flagged',
        'learning.assignment_due_soon',

        /*
         * Sales & Marketing gap-closure, Wave 6. See RecipientResolver's
         * ticketSlaBreachTargets() for the two named recipients.
         */
        'ticket.sla_breached',

        /*
         * CRM lead automation. Each names exactly one recipient that is a stored fact on the record at the moment it fires: the
         * owner (assigned_to) of the lead that was answered, or of the Opportunity that has gone quiet / passed its closing date.
         */
        'crm.lead.replied',
        'crm.opportunity.inactive',
        'crm.opportunity.overdue',
        'crm.invoice.overdue',
        'crm.ticket.created',

        /*
         * PL5 (7 Dec 2026): a credential's valid-until date has passed (to the holder), and a development plan is past its due date (to its person, and
         * to the named approver while the plan still waits for approval). Both are emitted by a sweep command that nothing schedules yet, both are
         * in-app only (no e-mail template is seeded, so the e-mail channel has nothing to send even when it is enabled).
         * `assessment.requested` tells the assessor named on a newly launched assessment (RatingRequested::announce, called from the launch).
         */
        'certification.expired',
        'development_plan.overdue',
        'assessment.requested',

        /*
         * EV-B (Scenario B, 7 Dec 2026): a course with lessons and no valid assessment tells the organisation's administrators and HR (once per raise; one digest for a first sweep),
         * and the learners who finished while there was nothing to take are told once when the assessment is ready. Both IN-APP ONLY: the two templates are channel `inapp`, and the
         * e-mail rows of assessment.completed / certification.issued are not reused. Recipients are read again at delivery (RecipientResolver).
         */
        'lms.assessment_missing',
        'lms.assessment_ready',

        /*
         * Talent Management (closure run, 24 Dec 2026). IN-APP ONLY: the three templates are channel `inapp` (the migration that seeds them says so), so the e-mail step has nothing to send.
         * Recipients are read at delivery by RecipientResolver, inside the event's own organisation, and each must be a live, enabled person:
         *
         *   employee.hired                     a hire made by ACCEPTING AN OFFER: the new employee's reporting manager and the recruiter of the application are told
         *                                      "<name> accepted the offer and joins on <date>" (hireTeam()).
         *   performance.self_review_sent       the person a review is about sent their self-review to their manager (reviewManager()).
         *   performance.self_review_passed_on  somebody else (HR, a department head, the manager) moved the same review on to the manager's stage. A separate event because the audit
         *                                      sentence of the first one says that the ACTOR sent THEIR OWN self-review, which is not true when somebody else pressed the button.
         */
        'employee.hired',
        'performance.self_review_sent',
        'performance.self_review_passed_on',

        /*
         * Talent interviewer programme, wave 3 (26 Dec 2026). IN-APP ONLY, like the three above: the two templates are channel `inapp` (migration 2027_02_04_140000), so the e-mail step has
         * nothing to send. One event per PERSON on a panel; RecipientResolver::interviewPanel() reads the person again, from the roster row the payload names, at delivery. The `talent.` prefix keeps
         * them out of the seven pinned `recruitment.*` workflow events (Finish9RecruitmentCatalogueTest). A guest interviewer has no account and is e-mailed (InterviewGuestLinks), never listed here.
         *
         *   talent.interview_panel_notice  an interviewer was put on an interview, it moved, it was cancelled, or they were taken off it (payload `change`)
         *   talent.interview_feedback_due  an interviewer's scorecard is waiting (the sweep `talent:interview-sweep`, or HR's "Remind"); read again at delivery, so a person who has submitted since is not told
         */
        'talent.interview_panel_notice',
        'talent.interview_feedback_due',
    ];

    /**
     * THE TWO RUN-LEVEL CONTROLS OF THE E-MAIL VALVE (config/notify.php), set by `events:react` and never by an event:
     *
     *   - the AGE CUTOFF: an event older than this many days is recorded as `skipped` ("older than N days"): no in-app notice, no e-mail. null = `notify.max_event_age_days`, 0 = off.
     *   - the CIRCUIT BREAKER: after this many e-mails in one run the dispatcher stops and leaves every remaining event PENDING (no ledger row), for the next run. 0 = no limit.
     */
    private ?int $maxAgeDays = null;

    private int $emailBudget = 0;

    private int $emailsSent = 0;

    private int $heldBack = 0;

    public function __construct(
        private RecipientResolver $recipients,
        private NotificationSender $sender,
    ) {
    }

    public function useMaxAgeDays(?int $days): static
    {
        $this->maxAgeDays = $days === null ? null : max(0, $days);

        return $this;
    }

    public function useEmailBudget(int $max): static
    {
        $this->emailBudget = max(0, $max);
        $this->emailsSent = 0;
        $this->heldBack = 0;

        return $this;
    }

    /** The age cutoff in force, in days (0 = none). */
    public function maxAgeDays(): int
    {
        return $this->maxAgeDays ?? max(0, (int) config('notify.max_event_age_days', 7));
    }

    public function emailsSentThisRun(): int
    {
        return $this->emailsSent;
    }

    /** Events the circuit breaker left pending in this run. */
    public function heldBackThisRun(): int
    {
        return $this->heldBack;
    }

    private function isOlderThanCutoff(object $event, int $days): bool
    {
        if ($days <= 0) {
            return false;
        }

        try {
            return Carbon::parse((string) $event->occurred_at)->lt(now()->subDays($days));
        } catch (\Throwable) {
            // a date that cannot be read cannot be judged old: it is treated as today's behaviour was
            return false;
        }
    }

    /**
     * What `dispatch()` WOULD do with this event, without doing any of it (for `events:react --dry-run`). Writes nothing, sends nothing, returns no address.
     *
     * @return array{outcome: string, recipients: int, inapp: int, email: int, people: array<int, int>, refusals: array<string, int>}
     *         outcome: `skipped_old` | `no_recipient` | `deliver`; refusals: why an e-mail would NOT go, by short code, one per recipient
     */
    public function preview(object $event): array
    {
        $none = ['recipients' => 0, 'inapp' => 0, 'email' => 0, 'people' => [], 'refusals' => []];
        $days = $this->maxAgeDays();

        if ($this->isOlderThanCutoff($event, $days)) {
            return ['outcome' => 'skipped_old'] + $none;
        }

        $tenant = (int) $event->sub_institute_id;
        $people = $this->recipients->forEvent($event);

        if ($people === []) {
            return ['outcome' => 'no_recipient'] + $none;
        }

        $inapp = 0;
        $email = 0;
        $ids = [];
        $refusals = [];

        foreach ($people as $person) {
            $would = $this->sender->preview($event, $person, $tenant);
            $inapp += $would['inapp'] ? 1 : 0;
            $email += $would['email'] ? 1 : 0;
            if (! $would['email'] && $would['email_refusal'] !== null) {
                $refusals[$would['email_refusal']] = ($refusals[$would['email_refusal']] ?? 0) + 1;
            }
            $ids[] = (int) $person['user_id'];
        }

        return [
            'outcome' => 'deliver', 'recipients' => count($people), 'inapp' => $inapp, 'email' => $email,
            'people' => array_values(array_unique($ids)), 'refusals' => $refusals,
        ];
    }

    /**
     * The whole dry-run: the events this consumer has not seen (the same selection and order as `catchUp()`, at most `$limit`), each run through `preview()`, added up per organisation
     * and event type. READS ONLY. Nothing is written, nothing is sent, and the result holds counts and person ids, never an address.
     *
     * @return array{pending: int, examined: int, rows: array<string, array<string, int|string>>, people_total: int, refusals: array<string, int>}
     */
    public function previewPending(int $limit): array
    {
        $types = $this->handledTypes();
        $out = ['pending' => $this->pendingCount(), 'examined' => 0, 'rows' => [], 'people_total' => 0, 'refusals' => []];

        if ($types === []) {
            return $out;
        }

        $events = DB::table('g2g_event as e')
            ->leftJoin('g2g_event_delivery as d', function ($join) {
                $join->on('d.event_id', '=', 'e.id')
                    ->where('d.consumer', '=', self::CONSUMER);
            })
            ->whereNull('d.id')
            ->whereIn('e.type', $types)
            ->orderBy('e.occurred_at')
            ->orderBy('e.id')
            ->limit(max(1, $limit))
            ->get(['e.*']);

        $peopleByRow = [];
        $everyone = [];

        foreach ($events as $event) {
            $key = (int) $event->sub_institute_id . '|' . $event->type;
            $out['rows'][$key] ??= [
                'org' => (int) $event->sub_institute_id, 'type' => (string) $event->type,
                'events' => 0, 'skipped_old' => 0, 'inapp' => 0, 'email' => 0, 'people' => 0, 'no_recipient' => 0,
            ];
            $peopleByRow[$key] ??= [];

            $would = $this->preview($event);
            $out['examined']++;
            $out['rows'][$key]['events']++;
            $out['rows'][$key]['skipped_old'] += $would['outcome'] === 'skipped_old' ? 1 : 0;
            $out['rows'][$key]['no_recipient'] += $would['outcome'] === 'no_recipient' ? 1 : 0;
            $out['rows'][$key]['inapp'] += $would['inapp'];
            $out['rows'][$key]['email'] += $would['email'];

            foreach ($would['people'] as $id) {
                $peopleByRow[$key][$id] = true;
                $everyone[(int) $event->sub_institute_id . '|' . $id] = true;
            }
            foreach ($would['refusals'] as $code => $n) {
                $out['refusals'][$code] = ($out['refusals'][$code] ?? 0) + $n;
            }
        }

        foreach ($peopleByRow as $key => $ids) {
            $out['rows'][$key]['people'] = count($ids);
        }
        $out['people_total'] = count($everyone);
        uasort($out['rows'], static fn ($a, $b) => [$a['org'], $a['type']] <=> [$b['org'], $b['type']]);

        return $out;
    }

    public function handles(string $type): bool
    {
        return in_array($type, self::NOTIFIES, true);
    }

    /**
     * @throws \RuntimeException if called while replaying
     */
    public function dispatch(object $event): void
    {
        // FIRST LINE. Before any work, before any ledger write.
        ReplayMode::assertNotReplaying(self::CONSUMER);

        if (!$this->handles((string) $event->type)) {
            return;
        }

        // Idempotent per (event, consumer): a retry after a partial failure must
        // not send twice. The unique key on g2g_notification is what ultimately
        // enforces it per recipient; this is the cheap early exit.
        $already = DB::table('g2g_event_delivery')
            ->where('event_id', (int) $event->id)
            ->where('consumer', self::CONSUMER)
            ->where('status', 'done')
            ->exists();

        if ($already) {
            return;
        }

        $tenant = (int) $event->sub_institute_id;

        // THE AGE CUTOFF, BEFORE ANY RECIPIENT IS RESOLVED. A stale event must not become a fresh notice just because the clock was switched on late: it is recorded as skipped with
        // its reason, and nobody is told. The skip is permanent (a reactor's ledger is never cleared), which is why `events:react --dry-run` exists.
        $days = $this->maxAgeDays();
        if ($this->isOlderThanCutoff($event, $days)) {
            $this->ledger($event, 'skipped', "older than {$days} days");
            Log::channel('single')->info('notification.skipped_old', [
                'event_id' => $event->id,
                'type'     => $event->type,
                'tenant'   => $tenant,
                'days'     => $days,
            ]);
            return;
        }

        // THE CIRCUIT BREAKER. No ledger row: the event stays pending and the next run picks it up.
        if ($this->emailBudget > 0 && $this->emailsSent >= $this->emailBudget) {
            $this->heldBack++;
            return;
        }

        $people = $this->recipients->forEvent($event);

        // NO RECIPIENT IS A RESULT, NOT AN ERROR. A task rejected on a row whose
        // assignee was never set has nobody to tell. Recording it as `skipped`
        // rather than `done` keeps the two cases distinguishable in the ledger -
        // "we told nobody because there was nobody" is a different fact from "we
        // told everybody", and only one of them is worth investigating later.
        if ($people === []) {
            $this->ledger($event, 'skipped', 'no recipient resolved');
            Log::channel('single')->info('notification.no_recipient', [
                'event_id' => $event->id,
                'type'     => $event->type,
                'tenant'   => $tenant,
            ]);
            return;
        }

        $sent = 0;
        $failed = [];

        foreach ($people as $person) {
            try {
                $channels = $this->sender->send($event, $person, $tenant);
                if ($channels !== []) {
                    $sent++;
                }
                if (in_array('email', $channels, true)) {
                    $this->emailsSent++;
                }
            } catch (\Throwable $e) {
                $failed[] = $person['user_id'] . ': ' . $e->getMessage();
            }
        }

        // PARTIAL FAILURE IS RECORDED AS FAILURE. Marking a dispatch `done` when
        // one of three recipients threw would retire the event with a person
        // unnotified and no way to notice.
        $this->ledger(
            $event,
            $failed === [] ? 'done' : 'failed',
            $failed === [] ? null : implode(' | ', array_slice($failed, 0, 3))
        );

        Log::channel('single')->info('notification.dispatch', [
            'event_id'   => $event->id,
            'type'       => $event->type,
            'tenant'     => $tenant,
            'recipients' => count($people),
            'sent'       => $sent,
            'email_on'   => $this->sender->emailEnabled(),
        ]);
    }

    /**
     * One ledger row per (event, consumer), `attempts` counting the tries.
     *
     * It used to be `updateOrInsert(..., ['attempts' => DB::raw('attempts + 1')])`, which a SQL engine that refuses a column name inside VALUES (sqlite, and so every test) cannot run for
     * a NEW row. Update-or-insert is now explicit: the row exists -> `attempts + 1` in the UPDATE; it does not -> insert with 1 (what MariaDB made of the old form: the default 0 plus one).
     */
    private function ledger(object $event, string $status, ?string $error): void
    {
        $key = ['event_id' => (int) $event->id, 'consumer' => self::CONSUMER];
        $values = [
            'status'       => $status,
            'last_error'   => $error,
            'completed_at' => $status === 'done' ? now() : null,
        ];

        if (DB::table('g2g_event_delivery')->where($key)->exists()) {
            DB::table('g2g_event_delivery')->where($key)->update($values + ['attempts' => DB::raw('attempts + 1')]);

            return;
        }

        DB::table('g2g_event_delivery')->insert($key + $values + ['attempts' => 1]);
    }
}
