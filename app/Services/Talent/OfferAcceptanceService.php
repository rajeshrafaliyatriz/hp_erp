<?php

namespace App\Services\Talent;

use App\Services\HRMS\EmployeeFactory;
use Illuminate\Support\Facades\DB;

/**
 * Recording a candidate's answer to an offer, and the hire that follows a yes.
 *
 * ── WHY THIS IS A SERVICE AND NOT A CONTROLLER METHOD ───────────────────────
 *
 * Two callers now record the same fact:
 *
 *   TalentOfferController::accept()   HR records the answer on the candidate's behalf
 *   OfferResponseController::respond() the candidate answers their own link
 *
 * If both built the employee themselves they would drift, exactly as
 * `allocated_standards` and `jobtitle_id` drifted before EmployeeFactory existed.
 * So the sequence lives here once and both call it.
 *
 * IDEMPOTENT in two independent ways, because an accepted offer must never
 * produce two employees:
 *   1. an acceptance already marked accepted returns the employee it created;
 *   2. failing that, an existing employee with the candidate's email in this
 *      tenant is adopted rather than duplicated.
 */
class OfferAcceptanceService
{
    public function __construct(private EmployeeFactory $employees)
    {
    }

    /**
     * @return array{ok:bool, status:int, message:string, employee_id:?int, created:bool, invite:array}
     */
    public function accept(object $offer, int $tenantId, string $syear, ?int $actorId, string $decidedVia, ?string $note = null): array
    {
        $existing = $this->existingAcceptance($offer->id, $tenantId);

        // (1) Already accepted. Report the employee it produced; create nothing.
        if ($existing && $existing->decision === 'accepted') {
            return [
                'ok' => true,
                'status' => 200,
                'message' => 'This offer was already accepted.',
                'employee_id' => $existing->accepted_employee_id ? (int) $existing->accepted_employee_id : null,
                'created' => false,
                'invite' => ['sent' => false, 'error' => null],
            ];
        }

        // What the offer is IN EFFECT (an offer is valid for 14 days): a SENT offer past its last day is expired, though nothing was stored.
        $inEffect = OfferStatus::effective($offer);
        if (in_array($inEffect, ['rejected', 'expired'], true)) {
            return $this->fail('This offer is ' . $inEffect . ' and can no longer be accepted.', 422);
        }

        $application = DB::table('talent_job_applications')
            ->where('id', $offer->application_id)
            ->where('sub_institute_id', $tenantId)
            ->first();

        if (!$application) {
            return $this->fail('Application not found', 404);
        }

        if (strcasecmp((string) $application->status, 'Rejected') === 0) {
            return $this->fail('This candidate was rejected, so the offer can no longer be accepted. Move the application out of Rejected first if that was a mistake.', 422);
        }

        if (!$application->email) {
            return $this->fail('This candidate has no email address, so an employee record cannot be created.', 422);
        }

        // A new hire needs a profile: tbluser.user_profile_id is NOT NULL, and a
        // user whose profile does not resolve to a role_key is refused by every
        // profile-gated route in the product.
        $profileId = DB::table('tbluserprofilemaster')
            ->where('sub_institute_id', $tenantId)
            ->where('role_key', 'employee')
            ->value('id');

        if (!$profileId) {
            return $this->fail('This organisation has no Employee profile, so a new hire cannot be given one.', 422);
        }

        $posting = DB::table('talent_job_postings')
            ->where('id', $offer->job_id)
            ->where('sub_institute_id', $tenantId)
            ->first();

        $departmentId = $posting->department_id ?? null;

        /*
         * THE JOB ROLE, WHICH A HIRE NEVER USED TO GET - and where it now comes from (revised 21 Dec 2026).
         *
         * Without a role a hired candidate landed in the Employee Directory with an empty `allocated_standards`: no competency expectations, no role-based learning, nothing for
         * the 9-box or succession planning to read, while someone added by hand through Add Employee got one.
         *
         * The first version used the posting's TITLE, because `talent_job_postings.jobrole_id` then pointed at the global `s_jobrole` catalogue and `tbluser.allocated_standards`
         * holds an `s_user_jobrole` id (this organisation's own list). That is no longer true: the posting form now picks from the organisation's own list, so `jobrole_id` is an
         * `s_user_jobrole` id. Measured on the dev data of 21 Dec 2026: tenant 3, 63 of 63 postings resolve in s_user_jobrole; tenant 6, 17 of 18; only 1 of 18 matches the global
         * `s_jobrole`. So the posting's own choice is used FIRST (and checked to be a live role of THIS organisation); the exact title stays as the fallback for postings that
         * predate the picker. A miss leaves the column NULL - never the title text: an empty role is visibly missing, a name in an id column is corruption that looks like data.
         */
        $jobroleId = $this->jobroleFor($posting, $tenantId);

        // The work centre. Add Employee fills it from the department's centre (rule R7, EmployeeCenterRules); a hire did not, so every hired person arrived with none. Best effort
        // only: R8 ("a new employee must have a centre") is deliberately NOT enforced on this path, because accepting an offer must never fail over it.
        $locationId = $departmentId ? \App\Services\Org\DepartmentCenterRules::centerOf($tenantId, (int) $departmentId) : null;

        // (2) Adopt an employee that already exists for this address rather than
        // creating a second one - the same person may have been added by hand.
        // T-C10: findByEmail refuses a live but DISABLED account with a DomainException whose message is the sentence HR reads. Nothing is created, the offer is not accepted.
        try {
            $employeeId = $this->employees->findByEmail($tenantId, $application->email);
        } catch (\DomainException $disabled) {
            return $this->fail($disabled->getMessage(), 422);
        }

        // The manager the offer named, re-checked for this organisation (QF12). See hiringManagerId().
        $managerId = $this->hiringManagerId($offer, $tenantId, $posting);
        $created = false;

        // A person who left and is hired again (the same address) keeps their row: the leaving date of the old job must not follow them into the new one, or the access gate would refuse them
        // (S2 / E, 30 Dec 2026). Cleared only when it is earlier than the day the new job starts.
        if ($employeeId) {
            try {
                app(\App\Services\Talent\ExitAccessService::class)->reactivated($tenantId, (int) $employeeId, $actorId, $offer->start_date ? (string) $offer->start_date : null);
            } catch (\Throwable $e) {
                report($e);   // accepting an offer must never fail over the old leaving date: HR can clear it from the Directory
            }
        }

        try {
            if (!$employeeId) {
                $employeeId = $this->employees->create($tenantId, $actorId ?? 0, [
                    'first_name'      => $application->first_name,
                    'middle_name'     => $application->middle_name,
                    'last_name'       => $application->last_name,
                    'email'           => $application->email,
                    'mobile'          => $application->mobile,
                    'department_id'   => $departmentId ? (int) $departmentId : null,
                    // EmployeeFactory writes BOTH allocated_standards and
                    // jobtitle_id from this one value, and emits
                    // employee.role_assigned so the role's mandatory learning
                    // is assigned. Null when the title did not resolve.
                    'allocated_standards' => $jobroleId ? (string) $jobroleId : null,
                    'user_profile_id' => (int) $profileId,
                    'joined_date'     => $offer->start_date,
                    // The Employee Directory's own manager field, which the profile card reads (QF12). Null when the offer named nobody usable.
                    'reporting_manager_id' => $managerId,
                ] + ($locationId ? ['location_id' => $locationId] : []), [
                    'department_id'  => $departmentId,
                    'location_id'    => $locationId,
                    'effective_date' => $offer->start_date,
                    'remarks'        => 'Hired from offer #' . $offer->id,
                    'event_payload'  => ['offer_id' => (int) $offer->id, 'source' => 'offer_acceptance', 'via' => $decidedVia, 'jobrole_resolved' => (bool) $jobroleId, 'location_resolved' => (bool) $locationId],
                ]);
                $created = true;

                // Shift / Attendance / Schedule merge: the new person's first week. Never blocks the hire.
                $this->firstWeek((int) $employeeId, $tenantId, $offer, $departmentId ? (int) $departmentId : null, $actorId);

                // D6: what the requisition and the offer said (employment type, designation, grade, CTC) stays with the new person. Only for a person THIS call created: an adopted employee keeps
                // what they have. Never blocks the hire.
                $this->hireTerms((int) $employeeId, $tenantId, $offer, $posting, $actorId);
            }
        } catch (\Illuminate\Database\QueryException $e) {
            // tbluser_email_unique is global rather than per tenant.
            if ((int) ($e->errorInfo[1] ?? 0) === 1062) {
                return $this->fail('That email address is already in use by another account.', 422);
            }
            throw $e;
        }

        $this->recordDecision($existing, $offer, $application, $tenantId, $syear, $actorId, 'accepted', $decidedVia, $note, $employeeId);

        $invite = $created
            ? $this->employees->issueInvite($application->email, $tenantId)
            : ['sent' => false, 'error' => null];

        return [
            'ok' => true,
            'status' => 200,
            'message' => $created
                ? 'Offer accepted. The candidate is now an employee.'
                : 'Offer accepted. An employee already existed for this address and was linked.',
            'employee_id' => (int) $employeeId,
            'created' => $created,
            'invite' => $invite,
        ];
    }

    /**
     * A hire's first working week: the hours HR typed into the offer (`punchintime` / `punchouttime`) when both are
     * there, else the department's default shift, else nothing - the person stays "Schedule not set" and hours are
     * never invented (RosterWriter::forHire).
     *
     * AFTER the employee exists, and wrapped so that nothing here can fail a hire: the offer is accepted and the
     * person created whatever this does. A failure is logged, and HR sets the week from Schedules.
     */
    private function firstWeek(int $employeeId, int $tenantId, object $offer, ?int $departmentId, ?int $actorId): void
    {
        try {
            if (!\App\Services\Attendance\ShiftSchema::ready()) {
                return;
            }

            app(\App\Services\Attendance\RosterWriter::class)->forHire(
                $tenantId,
                $employeeId,
                isset($offer->punchintime) ? (string) $offer->punchintime : null,
                isset($offer->punchouttime) ? (string) $offer->punchouttime : null,
                $departmentId,
                $actorId
            );
        } catch (\Throwable $caught) {
            \Illuminate\Support\Facades\Log::warning('Could not give a new hire a first week', ['employee_id' => $employeeId, 'offer_id' => $offer->id ?? null, 'error' => $caught->getMessage()]);
        }
    }

    /**
     * The terms of the hire onto the new employee: employment type, designation, grade (the Employee Directory's own places for them) and the CTC (`hrms_employee_ctc`, HR only).
     *
     * AFTER the employee exists and wrapped so that nothing here can fail or slow a hire: the offer is accepted and the person created whatever this does (HireTerms never throws; the catch is a second
     * lock for a failure that is not its own, a container that cannot build it, say). The reason is logged WITHOUT the amount: no message of an exception is logged (a database error's message
     * carries the SQL with its values), and nothing about the terms goes into the hire's event payload, the answer or an audit line.
     */
    private function hireTerms(int $employeeId, int $tenantId, object $offer, ?object $posting, ?int $actorId): void
    {
        try {
            app(HireTerms::class)->record($tenantId, $employeeId, $offer, $posting, $actorId);
        } catch (\Throwable $caught) {
            \Illuminate\Support\Facades\Log::warning('Could not carry the terms of a hire onto the new employee', ['employee_id' => $employeeId, 'offer_id' => $offer->id ?? null, 'reason' => HireTerms::reasonOf($caught)]);
        }
    }

    /**
     * A no. Recorded with the same care as a yes: the offer and the application
     * both move, so the pipeline stops showing the candidate as live.
     *
     * @return array{ok:bool, status:int, message:string}
     */
    public function decline(object $offer, int $tenantId, string $syear, ?int $actorId, string $decidedVia, ?string $note = null): array
    {
        $existing = $this->existingAcceptance($offer->id, $tenantId);

        if ($existing && $existing->decision === 'accepted') {
            return $this->fail('This offer has already been accepted and cannot be declined.', 422);
        }

        if ($existing && $existing->decision === 'declined') {
            return ['ok' => true, 'status' => 200, 'message' => 'This offer was already declined.'];
        }

        // An offer that a newer one replaced (expired) or that HR already closed (rejected) can no longer be answered. Its link used to stay live: declining it
        // marked the candidate Rejected even while a newer offer was open or already accepted.
        if (in_array($offer->status, ['expired', 'rejected'], true)) {
            return $this->fail('This offer was replaced by a newer one or has been closed, so it can no longer be answered.', 422);
        }

        // A SENT offer past its last day (valid for 14 days) can no longer be answered either, no yes and no no: nobody can answer it.
        if (OfferStatus::effective($offer) === 'expired') {
            return $this->fail('This offer was valid until ' . \Illuminate\Support\Carbon::parse(substr((string) $offer->expires_at, 0, 10))->format('j M Y') . ' and can no longer be answered.', 422);
        }

        $application = DB::table('talent_job_applications')
            ->where('id', $offer->application_id)
            ->where('sub_institute_id', $tenantId)
            ->first(['id', 'email']);

        if ($application && DB::table('talent_offer_acceptances')
                ->where('application_id', $application->id)
                ->where('sub_institute_id', $tenantId)
                ->where('decision', 'accepted')
                ->whereNull('deleted_at')
                ->exists()) {
            return $this->fail('This candidate has already accepted an offer, so another one cannot be declined.', 422);
        }

        DB::transaction(function () use ($existing, $offer, $application, $tenantId, $syear, $actorId, $decidedVia, $note) {
            $this->recordDecision($existing, $offer, $application, $tenantId, $syear, $actorId, 'declined', $decidedVia, $note, null, false);

            DB::table('talent_offers')
                ->where('id', $offer->id)
                ->where('sub_institute_id', $tenantId)
                ->update(['status' => 'rejected', 'rejected_at' => now(), 'updated_at' => now()]);

            if ($application) {
                // Title Case: talent_job_applications.status is the pipeline
                // vocabulary in talent_jobapplicationcontroller::STATUSES.
                DB::table('talent_job_applications')
                    ->where('id', $application->id)
                    ->where('sub_institute_id', $tenantId)
                    ->update(['status' => 'Rejected', 'updated_at' => now()]);
            }
        });

        return ['ok' => true, 'status' => 200, 'message' => 'Your response has been recorded. Thank you for letting us know.'];
    }

    /**
     * The manager the offer named, if that person can really be this hire's manager (QF12, 5 Dec 2026).
     *
     * The offer form lets HR pick who the new person will report to (`talent_offers.reportmanager`, a tbluser id) and the onboarding journey already copies it, but the employee
     * record did not - so a hire's profile said "Reports to: Not recorded". It is copied now, into the Employee Directory's own field (`reporting_manager_id`, the master - DEC10).
     *
     * RE-CHECKED HERE, NOT TRUSTED: the offer form validates the id with `exists:tbluser,id`, which is global rather than per organisation, so an offer can hold the id of a person
     * of ANOTHER organisation, or of somebody since deleted. Only a person of THIS organisation who is not deleted is used - the same test the Directory form applies
     * (EmployeeDirectoryController::checkReferences). Anything else leaves the manager empty: an empty manager is visibly missing and can be set by hand, whereas another
     * organisation's person on a reporting line would be corruption that looks like data.
     */
    private function hiringManagerId(object $offer, int $tenantId, ?object $posting = null): ?int
    {
        // The person the offer named wins; when it named nobody usable, the hiring manager chosen on the requisition (talent_job_postings.hiring_manager_id) is used.
        foreach ([(int) ($offer->reportmanager ?? 0), (int) ($posting->hiring_manager_id ?? 0)] as $id) {
            if ($id <= 0) {
                continue;
            }

            $belongsHere = DB::table('tbluser')
                ->where('id', $id)
                ->where('sub_institute_id', $tenantId)
                ->whereNull('deleted_at')
                ->exists();

            if ($belongsHere) {
                return $id;
            }
        }

        return null;
    }

    /** The posting's own job role when it is a live role of this organisation, else the role whose name equals the posting title, else null. */
    private function jobroleFor(?object $posting, int $tenantId): ?int
    {
        if (!$posting) {
            return null;
        }

        $roles = fn () => DB::table('s_user_jobrole')->where('sub_institute_id', $tenantId)->whereNull('deleted_at');

        if (!empty($posting->jobrole_id)) {
            $id = $roles()->where('id', (int) $posting->jobrole_id)->value('id');
            if ($id) {
                return (int) $id;
            }
        }

        if (!empty($posting->title)) {
            $id = $roles()->where('jobrole', $posting->title)->value('id');
            if ($id) {
                return (int) $id;
            }
        }

        return null;
    }

    private function existingAcceptance($offerId, int $tenantId)
    {
        return DB::table('talent_offer_acceptances')
            ->where('offer_id', $offerId)
            ->where('sub_institute_id', $tenantId)
            ->whereNull('deleted_at')
            ->first();
    }

    /** Upsert the acceptance row, and move the application when the answer is yes. */
    private function recordDecision(
        $existing, object $offer, $application, int $tenantId, string $syear,
        ?int $actorId, string $decision, string $decidedVia, ?string $note,
        $employeeId, bool $moveApplication = true
    ): void {
        $write = function () use ($existing, $offer, $application, $tenantId, $syear, $actorId, $decision, $decidedVia, $note, $employeeId, $moveApplication) {
            $row = [
                'decision'             => $decision,
                'decided_at'           => now(),
                'decided_via'          => $decidedVia,
                'accepted_employee_id' => $employeeId,
                'candidate_email'      => $application->email ?? null,
                'note'                 => $note,
                'updated_by'           => $actorId,
                'updated_at'           => now(),
            ];

            if ($existing) {
                DB::table('talent_offer_acceptances')->where('id', $existing->id)->update($row);
            } else {
                DB::table('talent_offer_acceptances')->insert($row + [
                    'sub_institute_id' => $tenantId,
                    'syear'            => $syear,
                    'offer_id'         => (int) $offer->id,
                    'application_id'   => (int) $offer->application_id,
                    'created_by'       => $actorId,
                    'created_at'       => now(),
                ]);
            }

            if ($moveApplication && $application) {
                // Moves the candidate to the Hired column and feeds the dashboard's
                // offer-acceptance rate, which reads acceptance from this status.
                DB::table('talent_job_applications')
                    ->where('id', $application->id)
                    ->where('sub_institute_id', $tenantId)
                    ->update(['status' => 'Hired', 'updated_at' => now()]);
            }

            // Workflows (finish run D11): the answer was recorded, once per answer, in the same transaction (the early returns of accept() and decline() never get here). Ids and the
            // words "candidate" or "hr" only: never the note, the address or the pay. The recorder never fails the answer.
            if ($decision === 'accepted') {
                RecruitmentEvents::offerAccepted($offer, $tenantId, $actorId, $decidedVia);
            } else {
                RecruitmentEvents::offerDeclined($offer, $tenantId, $actorId, $decidedVia);
            }
        };

        // decline() already owns a transaction; accept() does not.
        DB::transactionLevel() > 0 ? $write() : DB::transaction($write);
    }

    private function fail(string $message, int $status): array
    {
        return ['ok' => false, 'status' => $status, 'message' => $message, 'employee_id' => null, 'created' => false, 'invite' => ['sent' => false, 'error' => null]];
    }
}
