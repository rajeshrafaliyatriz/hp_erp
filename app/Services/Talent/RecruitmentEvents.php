<?php

namespace App\Services\Talent;

use App\Domain\Audit\Audit;
use App\Domain\Audit\AuditContext;
use App\Domain\Audit\Floor\ChangeFloor;
use App\Domain\Audit\Floor\RouteDeclarations;
use App\Support\PersonalAccessTokenResolver;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * RECRUITMENT INTO WORKFLOWS (finish run of 24 Dec 2026, decision D11): the seven moments of hiring that a workflow may start from.
 *
 *   recruitment.application_stage_changed   a candidate's application moved to another stage        (ids and the two stage words)
 *   recruitment.interview_scheduled         an interview was put on the calendar                      (ids, the round)
 *   recruitment.interview_cancelled         HR cancelled an interview that had not started            (ids, where the candidate went)
 *   recruitment.offer_sent                  an offer reached the candidate (mailed, or handed over by link)
 *   recruitment.offer_accepted              an offer was accepted (by the candidate's link or by HR on their behalf)
 *   recruitment.offer_declined              an offer was declined (same two ways, and HR's Reject button)
 *   recruitment.requisition_decided         a step of a requisition's approval was decided             (approve or reject; whether it was the last step)
 *
 * WHAT A PAYLOAD HOLDS. Ids and plain words, nothing else: never a candidate's name, address, phone, salary, note, reason or the text of a letter. The facts go into the event's
 * `with` (payload.with.<key>), which is where the Automation registry reads them (TalentProvider). They are scalars only and `ChangeSet::scrub` drops a key that looks like a secret.
 *
 * ONE ROW IS BOTH THE AUDIT LINE AND THE WORKFLOW'S EVENT. The Audit Log already names these seven types (Domain/Audit/Catalogue/Recruitment.php) and the coverage floor writes them for the
 * routes that Domain/Audit/Routes/Recruitment.php declares. Two rows of one type for one click would start a workflow twice and show the click twice, so:
 *   - the event is written HERE, in the caller's own transaction, through `Audit::event(...)->write()` (EventRecorder underneath: the same row, the same enrichment), with the record's name
 *     and the status before and after, so the audit line is as complete as the floor's (and the floor, which stays silent for a request that already wrote its event, does not add a second);
 *   - when the request is the route the floor declares for ANOTHER type (an interview scheduled moves the candidate, an offer made is also `offer_created`), the floor is given its turn
 *     back after the write, so that click keeps its own typed line as well;
 *   - the schedule and the cancel of an interview are the two exceptions: the floor ALWAYS writes their line (a create; a status that really changes), the cancel's line is pinned by its
 *     own test as "the floor wrote it", and the schedule's line carries the date, the time, the interviewers and the place that nothing here should repeat. So they HAND their facts over to
 *     the floor (`audit.floor.with`, the way the floor documents for a controller) and write nothing themselves while the floor is on (`interviewScheduled`, `interviewCancelled`).
 *
 * FAIL OPEN, AND THROW-PROOF. An event that cannot be written (no event store on the host, a failed insert) never fails the hiring action and never rolls it back, and neither does an
 * object that lacks a column the recorder asked about: every public method is one `safely(...)`, the way every other Talent event is written. `AuditEntry::write` already answers 0 for a
 * host with no event store and spools any other failure.
 */
final class RecruitmentEvents
{
    public const APPLICATION_STAGE_CHANGED = 'recruitment.application_stage_changed';

    public const INTERVIEW_SCHEDULED = 'recruitment.interview_scheduled';

    public const INTERVIEW_CANCELLED = 'recruitment.interview_cancelled';

    public const OFFER_SENT = 'recruitment.offer_sent';

    public const OFFER_ACCEPTED = 'recruitment.offer_accepted';

    public const OFFER_DECLINED = 'recruitment.offer_declined';

    public const REQUISITION_DECIDED = 'recruitment.requisition_decided';

    /** Every type this class writes. */
    public const TYPES = [
        self::APPLICATION_STAGE_CHANGED,
        self::INTERVIEW_SCHEDULED,
        self::INTERVIEW_CANCELLED,
        self::OFFER_SENT,
        self::OFFER_ACCEPTED,
        self::OFFER_DECLINED,
        self::REQUISITION_DECIDED,
    ];

    /**
     * An application moved from one stage to another. Nothing is written when the two words are the same (a save that changed nothing is not a move).
     *
     * @param  object  $application  a row or a model of `talent_job_applications` (id, job_id, sub_institute_id, first_name, last_name)
     */
    public static function applicationStageChanged(object $application, ?string $from, ?string $to, ?int $actor = null, ?Request $request = null): void
    {
        self::safely(function () use ($application, $from, $to, $actor, $request) {
            $from = trim((string) $from);
            $to = trim((string) $to);

            if ($to === '' || strcasecmp($from, $to) === 0) {
                return;
            }

            self::write(
                self::APPLICATION_STAGE_CHANGED,
                (int) ($application->sub_institute_id ?? 0),
                $actor ?? self::actorOf($request),
                'job_application',
                (int) ($application->id ?? 0),
                self::nameOf($application),
                ['application_id' => (int) ($application->id ?? 0), 'job_id' => self::idOrNull($application->job_id ?? null), 'from_stage' => $from, 'to_stage' => $to],
                ['status' => $from],
                ['status' => $to],
                $request,
            );
        });
    }

    /**
     * An interview was put on the calendar. While the floor is on, its line for this create ("scheduled an interview", with the date, the time, the round, the interviewers, the place and
     * the status: everything the catalogue tracks for it) is the audit line and is always written, so the facts ride on THAT row (`handOver`) and nothing is written here: this class would
     * otherwise write a thinner line, or the floor a second one. With no floor (off, or no staff token) the event is written now.
     *
     * @param  object  $interview  a row or a model of `talent_interview_schedules`, just saved
     */
    public static function interviewScheduled(object $interview, ?int $actor = null, ?Request $request = null): void
    {
        self::safely(function () use ($interview, $actor, $request) {
            $request ??= self::currentRequest();
            $facts = [
                'interview_id' => (int) ($interview->id ?? 0),
                'application_id' => self::idOrNull($interview->applicant_id ?? null),
                'job_id' => self::idOrNull($interview->job_id ?? null),
                'round_no' => self::idOrNull($interview->round_no ?? null),
                'status' => self::word($interview->status ?? null),
            ];

            if ($request !== null && self::declaredType($request) === self::INTERVIEW_SCHEDULED && ChangeFloor::candidate($request)) {
                self::handOver($request, $facts);

                return;
            }

            self::write(
                self::INTERVIEW_SCHEDULED,
                (int) ($interview->sub_institute_id ?? 0),
                $actor ?? self::actorOf($request),
                'interview_schedule',
                (int) ($interview->id ?? 0),
                null,
                $facts,
                [],
                ['status' => self::word($interview->status ?? null)],
                $request,
            );
        });
    }

    /**
     * An interview was cancelled (talent_interviewschedulescontroller::cancel). Its audit line is the floor's (the route is declared, and the test of that line says the floor wrote it), so
     * the facts are HANDED OVER to the floor and nothing is written here; with no floor to hand them to (no staff token, the floor switched off) the event is written now.
     */
    public static function interviewCancelled(Request $request, int $tenant, ?int $actor, object $interview, ?string $candidateStatus, bool $candidateMovedBack): void
    {
        self::safely(function () use ($request, $tenant, $actor, $interview, $candidateStatus, $candidateMovedBack) {
            $facts = [
                'interview_id' => (int) ($interview->id ?? 0),
                'application_id' => self::idOrNull($interview->applicant_id ?? null),
                'job_id' => self::idOrNull($interview->job_id ?? null),
                'candidate_status' => self::word($candidateStatus),
                'candidate_moved_back' => $candidateMovedBack,
            ];

            if (self::declaredType($request) === self::INTERVIEW_CANCELLED && ChangeFloor::candidate($request)) {
                self::handOver($request, $facts);

                return;
            }

            self::write(self::INTERVIEW_CANCELLED, $tenant, $actor, 'interview_schedule', (int) ($interview->id ?? 0), null, $facts, ['status' => 'Scheduled'], ['status' => 'Cancelled'], $request);
        });
    }

    /** An offer reached the candidate: mailed by the system, or handed over by link. @param object $offer a row or a model of `talent_offers` */
    public static function offerSent(object $offer, ?int $actor = null, ?Request $request = null): void
    {
        self::safely(fn () => self::write(
            self::OFFER_SENT,
            (int) ($offer->sub_institute_id ?? 0),
            $actor ?? self::actorOf($request),
            'job_offer',
            (int) ($offer->id ?? 0),
            self::positionOf($offer),
            self::offerFacts($offer, 'sent'),
            ['status' => 'draft'],
            ['status' => 'sent'],
            $request,
        ));
    }

    /** An offer of this organisation was accepted. `$channel` says how: `candidate` (their own link) or `hr` (HR recorded it for them). */
    public static function offerAccepted(object $offer, int $tenant, ?int $actor, string $channel, ?Request $request = null): void
    {
        self::safely(fn () => self::write(
            self::OFFER_ACCEPTED,
            $tenant,
            $actor,
            'job_offer',
            (int) ($offer->id ?? 0),
            self::positionOf($offer),
            self::offerFacts($offer, 'accepted') + ['channel' => self::word($channel)],
            ['status' => (string) ($offer->status ?? 'sent')],
            ['status' => 'accepted'],
            $request,
        ));
    }

    /**
     * An offer of this organisation was declined: the candidate said no on their own link, or HR recorded the no (`$channel` `hr`: the Reject button). `$statusBefore` is the offer's status
     * before the answer when the caller has already changed it on the model (HR's Reject does); otherwise the model still holds it.
     */
    public static function offerDeclined(object $offer, int $tenant, ?int $actor, string $channel, ?Request $request = null, ?string $statusBefore = null): void
    {
        self::safely(fn () => self::write(
            self::OFFER_DECLINED,
            $tenant,
            $actor,
            'job_offer',
            (int) ($offer->id ?? 0),
            self::positionOf($offer),
            self::offerFacts($offer, 'rejected') + ['channel' => self::word($channel)],
            ['status' => $statusBefore ?? (string) ($offer->status ?? 'sent')],
            ['status' => 'rejected'],
            $request,
        ));
    }

    /**
     * One step of a requisition's approval was decided. `$decision` is `approved` or `rejected`; `$final` says whether it was the last step (the requisition is then live or turned down);
     * `$statusBefore` / `$statusAfter` are the posting's own status around the decision (they differ only when the last step approved it).
     *
     * @param  object  $posting  a row or a model of `talent_job_postings`
     */
    public static function requisitionDecided(object $posting, string $decision, bool $final, int $step, int $of, ?int $actor, ?string $statusBefore, ?string $statusAfter, ?Request $request = null): void
    {
        self::safely(fn () => self::write(
            self::REQUISITION_DECIDED,
            (int) ($posting->sub_institute_id ?? 0),
            $actor ?? self::actorOf($request),
            'job_posting',
            (int) ($posting->id ?? 0),
            self::titleOf($posting),
            ['job_id' => (int) ($posting->id ?? 0), 'decision' => self::word($decision), 'final' => $final, 'step' => $step, 'of' => $of],
            ['status' => (string) $statusBefore],
            ['status' => (string) $statusAfter],
            $request,
        ));
    }

    // ── the writing ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** Everything a public method does, including the building of its arguments from whatever object the caller holds (a stub, a row without a column), is inside this: it never throws. */
    private static function safely(callable $record): void
    {
        try {
            $record();
        } catch (\Throwable $e) {
            Log::debug('Recruitment event not recorded: ' . $e->getMessage());
        }
    }

    /**
     * @param  array<string, mixed>  $facts   ids and plain words (a null is dropped)
     * @param  array<string, mixed>  $before  the status words before and after, for the audit line
     * @param  array<string, mixed>  $after
     */
    private static function write(string $type, int $tenant, ?int $actor, string $entityType, int $entityId, ?string $label, array $facts, array $before, array $after, ?Request $request): void
    {
        if ($tenant <= 0 || $entityId <= 0) {
            return;
        }

        $request ??= self::currentRequest();
        $declared = self::declaredType($request);
        $alreadyRecorded = AuditContext::recordedThisRequest();

        Audit::event($type)
            ->tenant($tenant)
            ->actor($actor)
            ->subject($entityType, $entityId, $label)
            ->change($before, $after)
            ->with(array_filter($facts, static fn ($value) => $value !== null))
            ->write();

        // The click is a route the floor declares for ANOTHER type: that line is the click's own and is still wanted, so the floor gets its turn back. For the SAME type this row
        // IS the floor's line (it must not be written twice), and for a route nobody declared it replaces the generic "made a change" line.
        if ($declared !== null && $declared !== $type && ! $alreadyRecorded) {
            AuditContext::beginRequest();
        }
    }

    /** Facts for the coverage floor to put in the line it writes for this very request (`audit.floor.with`: plain scalars, never replacing what the floor writes itself). @param array<string, mixed> $facts */
    private static function handOver(Request $request, array $facts): void
    {
        $handed = (array) $request->attributes->get('audit.floor.with', []);
        $request->attributes->set('audit.floor.with', $handed + array_filter($facts, static fn ($value) => $value !== null && is_scalar($value)));
    }

    // ── small readers ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** The type the floor declares for the route being served (null: not a routed request, or a route nobody declared). */
    private static function declaredType(?Request $request): ?string
    {
        try {
            $route = $request?->route();

            if ($route === null) {
                return null;
            }

            $declared = RouteDeclarations::find($request->getMethod(), ltrim((string) $route->uri(), '/'), (string) $route->getActionName());

            return isset($declared['type']) ? (string) $declared['type'] : null;
        } catch (\Throwable) {
            return null;
        }
    }

    private static function currentRequest(): ?Request
    {
        try {
            return app()->bound('request') ? app('request') : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /** Who did it: the owner of the token the request carries (never a value from the request body). Null = nobody known (the system, a candidate's own link). */
    private static function actorOf(?Request $request): ?int
    {
        try {
            $request ??= self::currentRequest();
            $token = trim((string) ($request?->bearerToken() ?: $request?->input('token')));

            if ($token === '') {
                return null;
            }

            $id = PersonalAccessTokenResolver::findToken($token)?->tokenable?->id;

            return is_numeric($id) && (int) $id > 0 ? (int) $id : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /** @return array<string, mixed> */
    private static function offerFacts(object $offer, string $status): array
    {
        return [
            'offer_id' => (int) ($offer->id ?? 0),
            'application_id' => self::idOrNull($offer->application_id ?? null),
            'job_id' => self::idOrNull($offer->job_id ?? null),
            'status' => $status,
        ];
    }

    private static function idOrNull(mixed $value): ?int
    {
        return is_numeric($value) && (int) $value > 0 ? (int) $value : null;
    }

    private static function word(mixed $value): ?string
    {
        $word = trim((string) $value);

        return $word === '' ? null : mb_substr($word, 0, 60);
    }

    /** The name the audit line speaks of: a candidate's name (as the floor's line for the same type does: it is a column of the audit row, never part of the payload). */
    private static function nameOf(object $application): ?string
    {
        $name = trim(trim((string) ($application->first_name ?? '')) . ' ' . trim((string) ($application->last_name ?? '')));

        return $name === '' ? null : mb_substr($name, 0, 255);
    }

    private static function positionOf(object $offer): ?string
    {
        $position = trim((string) ($offer->position ?? ''));

        return $position === '' ? null : mb_substr($position, 0, 255);
    }

    private static function titleOf(object $posting): ?string
    {
        $title = trim((string) ($posting->title ?? ''));

        return $title === '' ? null : mb_substr($title, 0, 255);
    }
}
