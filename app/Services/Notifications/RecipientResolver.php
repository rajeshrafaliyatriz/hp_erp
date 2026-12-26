<?php

namespace App\Services\Notifications;

use App\Services\Leave\LeaveApprovalWorkflow;
use App\Services\Lms\CourseAlerts;
use App\Services\Lms\CourseAssessmentGate;
use App\Services\Talent\InterviewFeedbackState;
use App\Services\Talent\InterviewNotices;
use App\Services\Talent\InterviewRoster;
use App\Support\Competency\CredentialExpired;
use App\Support\Competency\PlanOverdue;
use App\Support\Competency\RatingRequested;
use App\Support\ColumnExists;
use App\Support\RoleKey;
use Illuminate\Support\Facades\DB;

/**
 * THE NAMED-CONSUMER TEST, AS CODE.
 *
 * Every method here answers one question: WHO acts on this, and how do we find
 * them? An event with no answer is not in this class, and is therefore never
 * notified.
 *
 * ─────────────────────────────────────────────────────────────────────────────
 * THE MEASUREMENT THAT SHAPED THIS FILE:
 *
 *   THERE IS NO EMPLOYEE -> MANAGER EDGE IN THIS PRODUCT.
 *
 *   tbluser.reporting_manager_id  ......  0 of 387 rows populated
 *   tbluser.supervisor_opt  ............  a FLAG ("Supervisor"/"Subordinate"),
 *                                         4 and 57 rows - it marks people, it
 *                                         does not link them
 *   every other manager-ish or supervisor-ish column in the schema (17 of them)
 *   is PER-CASE, not per-person:
 *      talent_offboarding_cases.manager_id .... 3/3
 *      task_management_projects.manager_id .... 3/3
 *      s_performance_reviews.manager_id ....... 16/228
 *
 * SO: A RECIPIENT COMES FROM THE EVENT OR FROM THE CASE THE EVENT REFERENCES.
 * There is no org-chart fallback because there is no org chart. Any notification
 * whose only plausible recipient is "the employee's manager" cannot be delivered
 * to anyone and is deferred, not shipped.
 * ─────────────────────────────────────────────────────────────────────────────
 *
 * Every recipient carries a REASON, stored on the notification row. Six months
 * from now "why did I get this?" is a support question, and the answer should be
 * in the data rather than in this file.
 */
class RecipientResolver
{
    /**
     * How many holders of a role one notification may reach.
     *
     * An escalation to "HR" in an institute with forty HR users must not become
     * forty notifications about one leave request. Bounded and repeatable beats
     * unbounded; an on-call rota is a product decision nobody has taken.
     */
    private const MAX_ROLE_RECIPIENTS = 5;

    /**
     * @return array<int, array{user_id:int, reason:string}>
     */
    public function forEvent(object $event): array
    {
        $payload = $this->payload($event);
        $tenant  = (int) $event->sub_institute_id;

        $out = match ($event->type) {
            'task.rejected'             => $this->taskAssignee($event, $payload, $tenant),
            'assessment.completed'      => $this->subjectOfEvent($payload, 'assessed_employee'),
            'certification.expiring'    => $this->certificationHolder($event, $payload, $tenant),
            'development_plan.approved' => $this->developmentPlanOwner($event, $payload, $tenant),
            'employee.offboarded'       => $this->offboardingCaseManager($event, $payload, $tenant),
            'rights.changed'            => $this->subjectOfEvent($payload, 'affected_user'),
            // X-11. The holder, from the payload CertificateIssuer wrote - the
            // certificate row exists before the event is emitted, so this
            // user_id is our record, not a caller's claim.
            'certification.issued'      => $this->subjectOfEvent($payload, 'certificate_holder'),

            // HRIT leave, Sprint 7 (F-128). See the three methods at the bottom
            // of this class for why these can be resolved and a line manager
            // still cannot.
            'leave.submitted'           => $this->approversOfOpenStep($event, $payload, $tenant),
            'leave.decided'             => $this->leaveApplicant($event, $payload, $tenant),
            'leave.escalated'           => $this->escalationTargets($event, $payload, $tenant),

            // Capability -> Learning (X-16). The learner for both learning
            // events - same shape as certification.issued, reading the
            // user_id CapabilityGapResponder / ScanLearningAssignmentsDue
            // wrote into the payload, which is our own record, not a
            // caller's claim. capability.course_gap_flagged has no learner
            // to tell - it is a thing that did NOT happen to anyone yet - so
            // it goes to HR/admin instead.
            'learning.auto_assigned'        => $this->subjectOfEvent($payload, 'auto_assigned_learner'),
            'learning.assignment_due_soon'  => $this->subjectOfEvent($payload, 'assignment_due_soon'),
            'capability.course_gap_flagged' => $this->capabilityAdmins($tenant),

            // Sales & Marketing gap-closure, Wave 6.
            'ticket.sla_breached'           => $this->ticketSlaBreachTargets($event, $payload, $tenant),

            // CRM lead automation: the record's own owner.
            'crm.lead.replied'              => $this->crmOwner('crm_leads', $event, $tenant, 'lead_owner'),
            'crm.opportunity.inactive',
            'crm.opportunity.overdue'       => $this->crmOwner('crm_opportunities', $event, $tenant, 'opportunity_owner'),
            'crm.invoice.overdue'           => $this->crmOwner('crm_invoices', $event, $tenant, 'invoice_owner'),
            'crm.ticket.created'            => $this->crmOwner('crm_tickets', $event, $tenant, 'ticket_assignee'),

            // PL5. Both read the row again at delivery, so a notice that stopped being true between the sweep and the delivery (the scheduler can be off for days)
            // reaches nobody and is recorded as skipped.
            'certification.expired'         => $this->expiredCredentialHolder($event, $payload, $tenant),
            'development_plan.overdue'      => $this->overduePlanPeople($event, $payload, $tenant),
            'assessment.requested'          => $this->requestedAssessor($event, $payload, $tenant),

            // EV-B (Scenario B). Both are read again at delivery: an alert that was resolved, or a learner who already passed, is told nothing.
            'lms.assessment_missing'        => $this->missingAssessmentAdmins($event, $payload, $tenant),
            'lms.assessment_ready'          => $this->assessmentReadyLearner($event, $payload, $tenant),

            // Talent Management (closure run, 24 Dec 2026). Both read the records again at delivery, inside the event's own organisation.
            'employee.hired'                    => $this->hireTeam($event, $payload, $tenant),
            'performance.self_review_sent',
            'performance.self_review_passed_on' => $this->reviewManager($event, $tenant),

            // Talent interviewer programme (wave 3, 26 Dec 2026): one event per PERSON on a panel. The person is read again, from the roster row the payload names, at delivery.
            'talent.interview_panel_notice',
            'talent.interview_feedback_due'     => $this->interviewPanel($event, $payload, $tenant),

            default                     => [],
        };

        // TENANT CHECK ON THE WAY OUT. A recipient resolved from a case row must
        // still belong to the event's tenant - the case tables are joined by id,
        // but an id is only unique per table, not per tenant, and one bad row
        // would notify a stranger at another company.
        return $this->keepOnlySameTenant($out, $tenant);
    }

    // ── the six ─────────────────────────────────────────────────────────────

    /** The person who has to redo the work. */
    private function taskAssignee(object $event, array $payload, int $tenant): array
    {
        $userId = (int) ($payload['task_allocated_to'] ?? 0);

        if ($userId === 0 && $event->entity_id) {
            $userId = (int) DB::table('task')
                ->where('id', (int) $event->entity_id)
                ->where('sub_institute_id', $tenant)
                ->value('task_allocated_to');
        }

        return $userId > 0 ? [['user_id' => $userId, 'reason' => 'task_assignee']] : [];
    }

    /** The holder, who is the only person who can renew it. */
    private function certificationHolder(object $event, array $payload, int $tenant): array
    {
        $userId = (int) ($payload['user_id'] ?? 0);

        if ($userId === 0 && $event->entity_id) {
            $userId = (int) DB::table('s_competency_certifications')
                ->where('id', (int) $event->entity_id)
                ->where('sub_institute_id', $tenant)
                ->value('user_id');
        }

        return $userId > 0 ? [['user_id' => $userId, 'reason' => 'certification_holder']] : [];
    }

    /** The person whose plan it is - they are the one who starts the courses. */
    private function developmentPlanOwner(object $event, array $payload, int $tenant): array
    {
        $userId = (int) ($payload['user_id'] ?? 0);

        if ($userId === 0 && $event->entity_id) {
            $userId = (int) DB::table('s_competency_development_plans')
                ->where('id', (int) $event->entity_id)
                ->where('sub_institute_id', $tenant)
                ->value('user_id');
        }

        return $userId > 0 ? [['user_id' => $userId, 'reason' => 'development_plan_owner']] : [];
    }

    /**
     * THE CASE MANAGER, NOT THE LINE MANAGER.
     *
     * talent_offboarding_cases.manager_id is populated on 3 of 3 rows, which is
     * why this one ships while capability.flag_raised - whose only recipient is a
     * line manager - does not.
     */
    private function offboardingCaseManager(object $event, array $payload, int $tenant): array
    {
        $managerId = (int) ($payload['manager_id'] ?? 0);

        if ($managerId === 0 && $event->entity_id) {
            $managerId = (int) DB::table('talent_offboarding_cases')
                ->where('id', (int) $event->entity_id)
                ->where('sub_institute_id', $tenant)
                ->value('manager_id');
        }

        return $managerId > 0 ? [['user_id' => $managerId, 'reason' => 'offboarding_case_manager']] : [];
    }

    /**
     * The subject of the event - the person it is ABOUT.
     *
     * G-SEC-12's IDENTITY vs SUBJECT distinction, on the delivery side: this reads
     * a user_id out of a payload, which is exactly the shape the security sweep
     * forbids for IDENTITY. It is correct here because the event was written by
     * EventRecorder from an already-authenticated context - the payload is OUR
     * record, not a caller's claim. Nothing in this class reads a request.
     */
    private function subjectOfEvent(array $payload, string $reason): array
    {
        $userId = (int) ($payload['user_id'] ?? $payload['subject_user_id'] ?? 0);

        return $userId > 0 ? [['user_id' => $userId, 'reason' => $reason]] : [];
    }

    // ── HRIT leave, Sprint 7 ────────────────────────────────────────────────

    /**
     * THE PEOPLE WHOSE TURN IT IS. Not "the manager", which is why this ships.
     *
     * The rule at the top of this class stands: a notification whose only
     * plausible recipient is a line manager is deferred, because there is no org
     * chart to resolve one from. This is not that. hrms_leave_approval_steps
     * records the exact ROLE that must decide THIS request, frozen when it was
     * submitted, and role_key resolves that role to real users in this tenant.
     * The recipient is read from our own record of who is being waited on.
     *
     * ONE SOURCE OF TRUTH FOR "WHOSE TURN". This reads the same pending step
     * that LeaveRequestApiController::decision() reads to decide who may act.
     * Two answers to that question would eventually disagree, and the version
     * that told the wrong person is the one nobody would notice.
     */
    private function approversOfOpenStep(object $event, array $payload, int $tenant): array
    {
        $leaveId = (int) ($payload['leave_id'] ?? $event->entity_id ?? 0);

        if ($leaveId <= 0) {
            return [];
        }

        $step = DB::table('hrms_leave_approval_steps')
            ->where('leave_id', $leaveId)
            ->where('sub_institute_id', $tenant)
            ->where('status', 'pending')
            ->orderBy('step_order')
            ->first();

        if (!$step) {
            return [];
        }

        /*
         * A STEP THAT NAMES A PERSON IS ANNOUNCED TO THAT PERSON.
         *
         * Without this branch the named approver is never told it is their turn:
         * `roleKeysFor('user')` is deliberately empty — a named-person step is
         * decided by a person, not a role — so `holdersOfChainRole()` would return
         * nobody and the request would sit pending with nobody aware of it.
         *
         * This reads the same frozen column `roleMayDecide()` reads, which is the
         * property this whole method's note insists on: one answer to "who may act",
         * not two that can disagree.
         */
        if (!empty($step->approver_user_id)) {
            return [[
                'user_id' => (int) $step->approver_user_id,
                'reason'  => 'leave_approver_named',
            ]];
        }

        return $this->holdersOfChainRole($step->approver_role, $tenant, 'leave_approver');
    }

    /** The person who asked for the leave, and is waiting to hear. */
    private function leaveApplicant(object $event, array $payload, int $tenant): array
    {
        $userId = (int) ($payload['employee_id'] ?? 0);

        if ($userId === 0 && $event->entity_id) {
            $userId = (int) DB::table('hrms_emp_leaves')
                ->where('id', (int) $event->entity_id)
                ->where('sub_institute_id', $tenant)
                ->value('user_id');
        }

        return $userId > 0 ? [['user_id' => $userId, 'reason' => 'leave_applicant']] : [];
    }

    /**
     * Whoever escalate_to resolves to - the people who can now act on it.
     *
     * Escalating without telling them is a row in a table, not an escalation.
     */
    private function escalationTargets(object $event, array $payload, int $tenant): array
    {
        $role = (string) ($payload['to_role'] ?? '');

        return $role === '' ? [] : $this->holdersOfChainRole($role, $tenant, 'leave_escalation_target');
    }

    /**
     * Everyone in this tenant who holds a chain role.
     *
     * Capped, and the cap is deliberate: an escalation to "HR" in an institute
     * with forty HR users should not become forty notifications about one leave
     * request. The first few by id is arbitrary but bounded and repeatable;
     * a proper on-call rota is a product decision nobody has taken.
     */
    private function holdersOfChainRole(string $chainRole, int $tenant, string $reason): array
    {
        return $this->holdersOfRoleKeys(LeaveApprovalWorkflow::roleKeysFor($chainRole), $tenant, $reason);
    }

    /**
     * Everyone in this tenant who holds any of these role_keys.
     *
     * Extracted from holdersOfChainRole() so a caller with no leave chain
     * role to go through - capabilityAdmins() below - can still resolve a
     * role-based recipient the same bounded, repeatable way.
     *
     * Capped at MAX_ROLE_RECIPIENTS: "no course exists for competency Y" in a
     * tenant with forty HR users must not become forty notifications.
     */
    private function holdersOfRoleKeys(array $roleKeys, int $tenant, string $reason): array
    {
        if ($roleKeys === []) {
            return [];
        }

        $ids = DB::table('tbluser as u')
            ->join('tbluserprofilemaster as p', 'p.id', '=', 'u.user_profile_id')
            ->where('u.sub_institute_id', $tenant)
            ->where('u.status', 1)
            ->whereIn('p.role_key', $roleKeys)
            ->orderBy('u.id')
            ->limit(self::MAX_ROLE_RECIPIENTS)
            ->pluck('u.id')
            ->all();

        return array_map(fn ($id) => ['user_id' => (int) $id, 'reason' => $reason], $ids);
    }

    /**
     * Admin/HR for this tenant - the recipient for a notification about
     * something nobody owns yet (a capability gap with no course to close
     * it), where "the employee's manager" is not viable (see this class's
     * header measurement) and there is no case row to read a manager off.
     *
     * Role keys come from RoleKey::ALIASES rather than being hardcoded here,
     * so this can never disagree with the `admin+hr` route gate the Capability
     * Gap Inbox itself is protected by.
     */
    private function capabilityAdmins(int $tenant): array
    {
        $roleKeys = array_values(array_unique(array_merge(
            RoleKey::ALIASES['admin'] ?? [],
            RoleKey::ALIASES['hr'] ?? []
        )));

        return $this->holdersOfRoleKeys($roleKeys, $tenant, 'capability_admin');
    }

    // ── Sales & Marketing gap-closure, Wave 6 ───────────────────────────────

    /**
     * The ticket's own assignee, ALWAYS - plus a named escalation contact,
     * where an admin configured one for that priority. Both ids are read
     * from the payload TicketSlaEscalator wrote at the moment it detected
     * the breach (our own record, not a caller's claim), with a DB fallback
     * via the ticket row itself, matching every other method in this class.
     *
     * Deliberately up to two DIFFERENT people, not a role: this is the
     * "named recipient" case the header's org-chart measurement says this
     * product CAN support when the name is a stored fact, which it is here
     * (crm_sla_policies.escalate_to_user_id is a person an admin picked, not
     * an inferred manager).
     */
    private function ticketSlaBreachTargets(object $event, array $payload, int $tenant): array
    {
        $assignedTo = (int) ($payload['assigned_to'] ?? 0);
        $escalateTo = (int) ($payload['escalate_to_user_id'] ?? 0);

        if ($assignedTo === 0 && $escalateTo === 0 && $event->entity_id) {
            $ticket = DB::table('crm_tickets')
                ->where('id', (int) $event->entity_id)
                ->where('sub_institute_id', $tenant)
                ->first(['assigned_to', 'priority']);

            if ($ticket) {
                $assignedTo = (int) ($ticket->assigned_to ?? 0);
                $escalateTo = (int) (DB::table('crm_sla_policies')
                    ->where('sub_institute_id', $tenant)
                    ->where('priority', $ticket->priority)
                    ->value('escalate_to_user_id') ?? 0);
            }
        }

        $out = [];

        if ($assignedTo > 0) {
            $out[] = ['user_id' => $assignedTo, 'reason' => 'ticket_assignee'];
        }

        if ($escalateTo > 0 && $escalateTo !== $assignedTo) {
            $out[] = ['user_id' => $escalateTo, 'reason' => 'sla_escalation_contact'];
        }

        return $out;
    }

    /** The owner (assigned_to) of the CRM record the event is about, read from the row itself (never from the payload), in the event's tenant. */
    private function crmOwner(string $table, object $event, int $tenant, string $reason): array
    {
        $owner = (int) (DB::table($table)->where('id', (int) $event->entity_id)->where('sub_institute_id', $tenant)->whereNull('deleted_at')->value('assigned_to') ?? 0);

        return $owner > 0 ? [['user_id' => $owner, 'reason' => $reason]] : [];
    }

    // ── PL5: credential expired, development plan overdue ───────────────────

    /**
     * The holder of a credential that has lapsed - IF it still has. The row is read again: a valid-until date that HR moved forward, a credential revoked or rejected since the
     * sweep, or one deleted, means the notice is no longer true, and telling nobody is the honest answer.
     */
    private function expiredCredentialHolder(object $event, array $payload, int $tenant): array
    {
        $id = (int) ($event->entity_id ?? $payload['certification_id'] ?? 0);
        if ($id <= 0) {
            return [];
        }

        $row = DB::table('s_competency_certifications')
            ->where('id', $id)
            ->where('sub_institute_id', $tenant)
            ->whereNull('deleted_at')
            ->first(['user_id', 'status', 'verification_status', 'expiry_date']);

        if (! $row || (int) $row->user_id <= 0 || ! CredentialExpired::isExpired($row->expiry_date, $row->status, $row->verification_status, now()->toDateString())) {
            return [];
        }

        return [['user_id' => (int) $row->user_id, 'reason' => CredentialExpired::REASON_HOLDER]];
    }

    /**
     * The person a plan is for, and the named approver only while the plan is still waiting for approval (they are the one holding it up). The row is read again: a plan finished,
     * rejected, put on hold or given a later due date since the sweep is no longer overdue, and nobody is told.
     */
    private function overduePlanPeople(object $event, array $payload, int $tenant): array
    {
        $planId = (int) ($event->entity_id ?? $payload['plan_id'] ?? 0);
        if ($planId <= 0) {
            return [];
        }

        $plan = DB::table(PlanOverdue::TABLE)
            ->where('id', $planId)
            ->where('sub_institute_id', $tenant)
            ->whereNull('deleted_at')
            ->first(['user_id', 'approver_id', 'approval_status', 'status', 'completed_at', 'due_date']);

        if (! $plan || ! PlanOverdue::isOverdue($plan->status, $plan->approval_status, (string) $plan->due_date, $plan->completed_at, now()->toDateString())) {
            return [];
        }

        return PlanOverdue::recipients((int) $plan->user_id, $plan->approver_id ? (int) $plan->approver_id : null, $plan->approval_status);
    }

    /**
     * The assessor named on an assessment that is still waiting for its rating. The row is read again: an assessment finished, deleted or handed to another assessor since it was
     * launched no longer asks THIS person for anything.
     */
    private function requestedAssessor(object $event, array $payload, int $tenant): array
    {
        $id = (int) ($event->entity_id ?? $payload['assessment_id'] ?? 0);
        if ($id <= 0) {
            return [];
        }

        $row = DB::table(RatingRequested::TABLE)
            ->where('id', $id)
            ->where('sub_institute_id', $tenant)
            ->whereNull('deleted_at')
            ->first(['assessor_id', 'status']);

        if (! $row || (int) $row->assessor_id <= 0 || ! RatingRequested::isOpen($row->status) || (int) $row->assessor_id !== (int) ($payload['assessor_id'] ?? 0)) {
            return [];
        }

        return [['user_id' => (int) $row->assessor_id, 'reason' => RatingRequested::REASON_ASSESSOR]];
    }

    // ── EV-B: a course with no valid assessment, and the assessment becoming ready ──────────────────────

    /**
     * The organisation's administrators and HR (capabilityAdmins, at most 5) - while the alert this event announced is still open and still the same raise. A digest stands for many alerts
     * raised together on a first sweep and is addressed to the same people. An alert resolved, dismissed or reopened since the event was recorded is no longer the news.
     */
    private function missingAssessmentAdmins(object $event, array $payload, int $tenant): array
    {
        if (! empty($payload['digest'])) {
            return $this->capabilityAdmins($tenant);
        }

        $id = (int) ($event->entity_id ?? $payload['alert_id'] ?? 0);
        if ($id <= 0) {
            return [];
        }

        $alert = DB::table(CourseAlerts::TABLE)->where('id', $id)->where('sub_institute_id', $tenant)->where('status', 'open')->whereNull('deleted_at')->first(['raise_count']);
        if (! $alert || (int) $alert->raise_count !== (int) ($payload['raise_count'] ?? $alert->raise_count)) {
            return [];
        }

        return $this->capabilityAdmins($tenant);
    }

    /**
     * The learner whose enrolment carries the "waiting" marker - while it still does, the course's assessment is still valid and they hold no certificate for it. A learner who passed
     * before the clock ran is not told to take an assessment they have already passed.
     */
    private function assessmentReadyLearner(object $event, array $payload, int $tenant): array
    {
        $enrolmentId = (int) ($event->entity_id ?? $payload['enrolment_id'] ?? 0);
        if ($enrolmentId <= 0) {
            return [];
        }

        $row = DB::table('lms_course_enroll')
            ->where('id', $enrolmentId)
            ->where(fn ($q) => $q->where('sub_institute_id', $tenant)->orWhereNull('sub_institute_id'))
            ->whereNull('deleted_at')
            ->whereNotNull('awaiting_assessment_since')
            ->first(['user_id', 'course_id']);

        if (! $row || (int) $row->user_id <= 0 || (int) $row->user_id !== (int) ($payload['user_id'] ?? 0)) {
            return [];
        }

        $gate = new CourseAssessmentGate();
        if (! $gate->assess($tenant, (int) $row->course_id)['valid'] || $gate->holdsCertificate($tenant, (int) $row->user_id, (int) $row->course_id)) {
            return [];
        }

        return [['user_id' => (int) $row->user_id, 'reason' => CourseAlerts::REASON_LEARNER]];
    }

    // ── Talent Management (closure run, 24 Dec 2026): a hire from an accepted offer, a self-review that reached the manager ──────────────────────────────────────

    /**
     * The two people a hire made by ACCEPTING AN OFFER is for: the reporting manager the new employee record names, and the recruiter of the application the offer was made on
     * (`talent_job_applications.recruiter_id`, a person of the same organisation chosen from the hiring team). Either may be missing; nobody is a result, not an error.
     *
     * ONLY AN ACCEPTED OFFER. EmployeeFactory records `employee.hired` for every person it creates, including one added by hand through Add Employee, who accepted nothing and has no
     * application (so no recruiter): "<name> accepted the offer" would be false. OfferAcceptanceService writes `source = offer_acceptance` and the `offer_id` into that event's payload, and
     * that is what is asked here; any other hire tells nobody.
     *
     * Both people are read NOW, from the records, not from the event: a manager or recruiter who was changed, disabled or deleted between the hire and the delivery is not told.
     */
    private function hireTeam(object $event, array $payload, int $tenant): array
    {
        $offerId = (int) ($payload['offer_id'] ?? 0);
        $employeeId = (int) ($event->entity_id ?? 0);

        if (($payload['source'] ?? null) !== 'offer_acceptance' || $offerId <= 0 || $employeeId <= 0) {
            return [];
        }

        $candidates = [];

        $managerId = (int) DB::table('tbluser')->where('id', $employeeId)->where('sub_institute_id', $tenant)->value('reporting_manager_id');
        if ($managerId > 0) {
            $candidates[] = ['user_id' => $managerId, 'reason' => 'hire_reporting_manager'];
        }

        // The column came with the bulk-recruiting migration (22 Dec 2026): a host that has not run it has no recruiter to name, which is not a reason to fail the delivery.
        if (ColumnExists::has('talent_job_applications', 'recruiter_id')) {
            $recruiterId = (int) DB::table('talent_offers as o')
                ->join('talent_job_applications as a', function ($join) {
                    $join->on('a.id', '=', 'o.application_id')->whereColumn('a.sub_institute_id', 'o.sub_institute_id');
                })
                ->where('o.id', $offerId)
                ->where('o.sub_institute_id', $tenant)
                ->value('a.recruiter_id');

            if ($recruiterId > 0) {
                $candidates[] = ['user_id' => $recruiterId, 'reason' => 'hire_recruiter'];
            }
        }

        return $this->liveOnce($candidates, $tenant);
    }

    /**
     * The manager a self-review has reached: the one NAMED ON THE REVIEW, else the person's REPORTING MANAGER (`tbluser.reporting_manager_id`) - the first of the two who is a live,
     * enabled person of this organisation. Never the person themselves (a review whose manager is its own subject has nobody to tell), and never the one who has just moved the review
     * (nobody is told about their own click: a manager who presses "move to the next stage" is the manager the review has reached). A named manager who is not the actor is told; the
     * reporting manager is the fallback for a manager who is MISSING or has left, not for one who simply pressed the button.
     */
    private function reviewManager(object $event, int $tenant): array
    {
        $reviewId = (int) ($event->entity_id ?? 0);
        $review = $reviewId > 0
            ? DB::table('s_performance_reviews')->where('id', $reviewId)->where('sub_institute_id', $tenant)->first(['user_id', 'manager_id'])
            : null;

        if (! $review) {
            return [];
        }

        $personId = (int) $review->user_id;
        $actorId = (int) ($event->actor_id ?? 0);
        $reportingId = $personId > 0 ? (int) DB::table('tbluser')->where('id', $personId)->where('sub_institute_id', $tenant)->value('reporting_manager_id') : 0;

        $candidates = [];
        if ((int) $review->manager_id > 0) {
            $candidates[] = ['user_id' => (int) $review->manager_id, 'reason' => 'review_manager'];
        }
        if ($reportingId > 0) {
            $candidates[] = ['user_id' => $reportingId, 'reason' => 'reporting_manager'];
        }

        foreach ($this->liveOnce($candidates, $tenant) as $candidate) {
            if ($candidate['user_id'] === $personId) {
                continue;
            }

            return $candidate['user_id'] === $actorId ? [] : [$candidate];
        }

        return [];
    }

    // ── Talent interviewer programme (wave 3, 26 Dec 2026): an interviewer told about their interview, and reminded that their scorecard is waiting ────────────────

    /**
     * The ONE employee a panel notice or a scorecard reminder is for: the person on the roster row (`talent_interview_interviewers`) that the event's `participant_id` names, on THIS event's
     * interview, inside the event's organisation, read NOW and not from the event. Nobody is a result, not an error.
     *
     *   - never a GUEST (a row with no user): a guest has no account and is e-mailed by InterviewGuestLinks;
     *   - never somebody who is not a live, ENABLED user of this organisation (`tbluser.status` is 1, never the word 'active'; not deleted);
     *   - `talent.interview_panel_notice`: assigned, rescheduled and cancelled go to a person who is ACTIVE on the interview now; `removed` goes to a person who is REMOVED from it now (being told you
     *     were taken off is the point of the notice). A person who was excused, who said they did not attend, or who was removed after being told "assigned" is not told the rest;
     *   - `talent.interview_feedback_due`: only while the scorecard is STILL owed at delivery, by the one definition (InterviewFeedbackState): the sweep and the delivery can be ten minutes
     *     apart, and a person who submitted in between is not reminded.
     */
    private function interviewPanel(object $event, array $payload, int $tenant): array
    {
        $interviewId = (int) ($event->entity_id ?? $payload['interview_id'] ?? 0);
        $participantId = (int) ($payload['participant_id'] ?? 0);

        if ($interviewId <= 0 || $participantId <= 0 || ! InterviewRoster::tracked()) {
            return [];
        }

        $row = DB::table(InterviewRoster::PARTICIPANTS)
            ->where('id', $participantId)
            ->where('interview_id', $interviewId)
            ->where('sub_institute_id', $tenant)
            ->first(['user_id', 'state']);

        if ($row === null || $row->user_id === null || (int) $row->user_id <= 0) {
            return [];
        }

        $userId = (int) $row->user_id;

        if ($event->type === InterviewNotices::DUE_EVENT) {
            $owed = InterviewFeedbackState::forUser($tenant, $userId, [$interviewId])[$interviewId]['pending'] ?? false;

            return $owed ? $this->liveOnce([['user_id' => $userId, 'reason' => 'interview_scorecard_owed']], $tenant) : [];
        }

        $change = $payload['change'] ?? null;

        if (! in_array($change, InterviewNotices::CHANGES, true)) {
            return [];
        }

        $state = $change === InterviewNotices::REMOVED ? InterviewRoster::STATE_REMOVED : InterviewRoster::STATE_ACTIVE;

        return (string) $row->state === $state ? $this->liveOnce([['user_id' => $userId, 'reason' => 'interview_panel_member']], $tenant) : [];
    }

    /**
     * Of these people, the ones who are live (not deleted) and enabled (`status` 1) members of this organisation, once each, in the order given (the first reason for a person wins).
     *
     * @param  list<array{user_id:int, reason:string}>  $candidates
     * @return list<array{user_id:int, reason:string}>
     */
    private function liveOnce(array $candidates, int $tenant): array
    {
        if ($candidates === []) {
            return [];
        }

        $live = DB::table('tbluser')
            ->whereIn('id', array_column($candidates, 'user_id'))
            ->where('sub_institute_id', $tenant)
            ->where('status', 1)
            ->whereNull('deleted_at')
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $out = [];
        foreach ($candidates as $candidate) {
            if (in_array($candidate['user_id'], $live, true) && ! isset($out[$candidate['user_id']])) {
                $out[$candidate['user_id']] = $candidate;
            }
        }

        return array_values($out);
    }

    // ── plumbing ────────────────────────────────────────────────────────────

    private function payload(object $event): array
    {
        if (is_array($event->payload)) {
            return $event->payload;
        }
        $decoded = json_decode((string) ($event->payload ?? ''), true);

        return is_array($decoded) ? $decoded : [];
    }

    private function keepOnlySameTenant(array $recipients, int $tenant): array
    {
        if ($recipients === []) {
            return [];
        }

        $ids = array_column($recipients, 'user_id');
        $valid = DB::table('tbluser')
            ->whereIn('id', $ids)
            ->where('sub_institute_id', $tenant)
            ->pluck('id')
            ->map(fn ($v) => (int) $v)
            ->all();

        return array_values(array_filter(
            $recipients,
            fn ($r) => in_array($r['user_id'], $valid, true)
        ));
    }
}
