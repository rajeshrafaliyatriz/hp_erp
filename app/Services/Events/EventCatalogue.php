<?php

namespace App\Services\Events;

/**
 * THE EVENT CATALOGUE — `05-data-flow-contracts.md` §2.1 and §2.2, as code.
 *
 * It is here rather than in a table because these are DESIGN decisions, not
 * tenant data: which events exist, who consumes them, and whether a consumer may
 * run on replay. A tenant cannot make a reactor replayable.
 *
 * THREE INVARIANTS, enforced by assertInvariants() rather than by review:
 *
 *   1. `kind` on EVERY consumer row. P or R, never blank.
 *   2. Every shipped event has at least one consumer that DOES something - the
 *      NAMED-CONSUMER TEST. An event nobody listens to is a slower log.
 *   3. NO REACTOR DOWNSTREAM OF A PROJECTOR. A projector that could invoke a
 *      reactor would make rebuild unsafe through the back door. Where a
 *      projection should cause a reaction, the projector emits a NEW event and
 *      the reactor subscribes to that.
 *
 * ─────────────────────────────────────────────────────────────────────────────
 * A GUESSED `from` IN AN EVENT STORE IS WORSE THAN NO EVENT, BECAUSE IT LOOKS
 * LIKE HISTORY.
 *
 *   An event is a claim about what happened. `task.status_changed` claims a
 *   transition FROM one state TO another - and only the code holding both sides
 *   can make that claim honestly. A caller that emits it after writing knows the
 *   NEW value and is guessing the old one.
 *
 *   A wrong `from` does not read as an error. It reads as a fact, and it is
 *   replayed as one by every projector downstream. **An absent event leaves a
 *   gap somebody notices; a fabricated one silently corrupts the record.**
 *
 *   This is why `TaskStatusWriter` emits `task.status_changed` itself (T-01)
 *   rather than letting its five callers do it.
 * ─────────────────────────────────────────────────────────────────────────────
 *
 * Deferred events carry a TRIGGER. An event deferred without one is an event
 * nobody will remember to enable.
 */
class EventCatalogue
{
    public const PROJECTOR = 'P';   // pure, replayable, ledger cleared on rebuild
    public const REACTOR   = 'R';   // touches the world, live only, ledger PERMANENT

    /**
     * G-EVT-03: `ProficiencyService` REMOVED from capability.flag_resolved,
     * assessment.completed, course.completed and employee.role_assigned.
     *
     * IT RESOLVES AND IT IS NOT A CONSUMER. One public method, `rollUp()`, a
     * query. No handles(), no project(), no CONSUMER, no catchUp, no delivery
     * ledger entry, and no mention of any event type. Its only callers are
     * CompetencyGapController and NineBoxController - both READ paths.
     *
     * G-EVT-01's check asks whether a name RESOLVES. This one resolved. THAT IS
     * NOT THE SAME AS DOING THE WORK, and the difference is now its own
     * invariant below.
     *
     * NO EVENT DIED: each of the four keeps a real consumer
     * (CapabilityEvidenceProjector, NotificationDispatcher, CertificateIssuer,
     * LearningAssigner respectively), so the named-consumer test still passes.
     * PROFICIENCY IS NOT PROJECTED AT ALL - rollUp() derives it ON READ from
     * competency_kasba_rating. That is a design, not an omission, and it is why
     * GapRecalculator is DROPPED rather than deferred: nothing is stored, so
     * nothing needs recalculating.
     */
    /** @var array<string, array<string, string>> event => consumer => kind */
    public const SHIPPED = [
        // Consumed by OnboardingLauncher, which creates the onboarding journey
        // from the hire's offer_id. Was in NOT_SHIPPED until that reactor existed.
        //
        // T-C16 (closure run, 24 Dec 2026): ALSO consumed by NotificationDispatcher, which tells the new employee's reporting manager and the recruiter of the application, in the app,
        // "<name> accepted the offer and joins on <date>" (RecipientResolver::hireTeam). It was never in NOT_NOTIFIED (that list is for notices a consumer has deferred; this event simply
        // had no notifier), so there was nothing to move out of it: the rule that applies is the other one, "a notified event must be declared here with the dispatcher as its consumer".
        //
        // WHAT IS DELIBERATELY NOT ANNOUNCED, with the trigger that would change it:
        //   - a person added by hand through Add Employee (also `employee.hired`): they accepted no offer and have no application, so there is no recruiter and "accepted the offer" would be
        //     false. The dispatcher tells nobody for a hire whose payload does not say `source = offer_acceptance`. TRIGGER: the owner asks for "a new joiner" notice to the manager of every
        //     hire, whichever way it was made (then it needs its own wording, not this one).
        //   - an offer accepted by a person who ALREADY has an account (OfferAcceptanceService adopts it and records no `employee.hired`). TRIGGER: OfferAcceptanceService records an
        //     event for an adoption (then the same recipients can be read from it).
        'employee.hired' => [
            'OnboardingLauncher'     => self::REACTOR,
            'NotificationDispatcher' => self::REACTOR,
        ],
        // Closure run, 24 Dec 2026. A self-review reached the manager's stage: sent by the person ('sent') or moved on by somebody else ('passed_on'). Both are ALSO the typed audit line of
        // the click (Audit/Catalogue/Performance.php): the controller records them with Audit::event, which marks the request as recorded, so the coverage floor stays silent and the log
        // holds one complete line. The dispatcher tells the manager named on the review, else the person's reporting manager (RecipientResolver::reviewManager).
        'performance.self_review_sent' => [
            'NotificationDispatcher' => self::REACTOR,
        ],
        'performance.self_review_passed_on' => [
            'NotificationDispatcher' => self::REACTOR,
        ],
        // Talent interviewer programme, wave 3 (26 Dec 2026). An interviewer on a panel is told, in the app, when they are put on an interview, when it moves or is cancelled, when they are taken off it,
        // and when their scorecard is waiting. One event per person, written by App\Services\Talent\InterviewNotices (after the response, with an idempotency key); the dispatcher reads the person again at
        // delivery (RecipientResolver::interviewPanel). The `talent.` prefix keeps them out of the seven pinned `recruitment.*` workflow events. A guest interviewer has no account and is e-mailed instead.
        'talent.interview_panel_notice' => [
            'NotificationDispatcher' => self::REACTOR,
        ],
        'talent.interview_feedback_due' => [
            'NotificationDispatcher' => self::REACTOR,
        ],
        'task.rejected' => [
            'CapabilityEvidenceProjector' => self::PROJECTOR,
            'TaskStatusProjector'         => self::PROJECTOR,
            'NotificationDispatcher'      => self::REACTOR,
        ],
        'task.status_changed' => [
            'TaskStatusProjector'         => self::PROJECTOR,
        ],
        'task.reopened' => [
            'CapabilityEvidenceProjector' => self::PROJECTOR,
        ],
        // X-06: NotificationDispatcher REMOVED from this event. RemediationRecommender
        // still consumes it, so the event survives the named-consumer test.
        //
        // NEVER EMITTED, STILL. See `competency.rating_changed` below for the
        // chain that now actually does "a rating moved -> check the gap ->
        // assign a course or flag HR" - built as its own event rather than by
        // wiring an emitter onto this one, because RemediationRecommender's own
        // header argues in writing that a FLAG must never AUTO-ASSIGN, and this
        // feature's whole point is to assign one. Overloading this event would
        // mean reversing that documented decision on a name that means
        // something narrower. Left here, unemitted, rather than deleted, so a
        // future `capability.flag_raised` consumer is not mistaken for dead.
        'capability.flag_raised' => [
            'RemediationRecommender'      => self::REACTOR,
        ],
        'capability.flag_resolved' => [
            'CapabilityEvidenceProjector' => self::PROJECTOR,
        ],

        /*
         * Capability -> Learning. A capability rating changed (any of the 5
         * write paths RatingWriter now covers - manual, self, kasba_library,
         * assessment, quiz), once per (user, competency) per logical write.
         *
         * Deliberately NOT `competency.gap_detected` - see that entry in
         * NOT_SHIPPED, DROPPED because a gap is derived and recomputing it is
         * not a state change. This event names the thing that DID change (the
         * rating) and lets its one consumer re-derive whether a gap opened or
         * closed, fresh, via ResolvesCompetencyGap - never a guessed before/
         * after level in the payload (EventCatalogue's own header explains why
         * a guessed `from` is worse than no event).
         */
        'competency.rating_changed' => [
            'CapabilityGapResponder'      => self::REACTOR,
            'AuditLogProjector'           => self::PROJECTOR,
        ],

        /*
         * A course got mapped (or re-mapped) to one or more competencies.
         * Closes the HR course-request loop: CapabilityGapResponder re-checks
         * everyone still waiting on that competency and assigns the course to
         * them, rather than the gap staying open until their next rating tick.
         */
        'competency.course_mapped' => [
            'CapabilityGapResponder'      => self::REACTOR,
            'AuditLogProjector'           => self::PROJECTOR,
        ],

        /*
         * CapabilityGapResponder assigned a course to close a detected gap.
         * Tells the learner - the one notification `employee.role_assigned`
         * never had (it is not in NOTIFIES either; this is the gap-driven
         * path specifically, named separately because its recipient reason
         * and copy are about a GAP, not a role change).
         */
        'learning.auto_assigned' => [
            'NotificationDispatcher'      => self::REACTOR,
            'AuditLogProjector'           => self::PROJECTOR,
        ],

        /*
         * CapabilityGapResponder found a gap with no mapped course. Tells
         * admin/HR - see RecipientResolver::capabilityAdmins() for why that is
         * the only viable recipient (no employee->manager edge exists).
         */
        'capability.course_gap_flagged' => [
            'NotificationDispatcher'      => self::REACTOR,
            'AuditLogProjector'           => self::PROJECTOR,
        ],

        /*
         * ScanLearningAssignmentsDue (daily sweep). Tells the learner their
         * gap-driven (or any) course is due soon.
         */
        'learning.assignment_due_soon' => [
            'NotificationDispatcher'      => self::REACTOR,
            'AuditLogProjector'           => self::PROJECTOR,
        ],

        /*
         * Same sweep, past the due date. PROJECTOR ONLY, deliberately - see
         * ScanLearningAssignmentsDue's header: the overdue backlog has not
         * been measured yet, and task.overdue's history is the warning for
         * why that measurement has to come before this notifies anybody.
         */
        'learning.assignment_overdue' => [
            'AuditLogProjector'           => self::PROJECTOR,
        ],
        'assessment.completed' => [
            'NotificationDispatcher'      => self::REACTOR,
        ],
        'course.completed' => [
            'CertificateIssuer'           => self::REACTOR,
            // Awards the badge at the moment the course was finished, rather
            // than leaving the read path to guess the date - see the class.
            'AchievementAwarder'          => self::REACTOR,
        ],
        /*
         * S1 (9 Dec 2026, owner decision D3). Recorded ONCE per enrolment by App\Services\Lms\CourseLifecycle when a learner finishes every lesson (and counted session) of a
         * course that has NO valid assessment: the enrolment is completed, but nothing was assessed. It is deliberately NOT `course.completed`, because that event is what
         * CertificateIssuer turns into a certificate. The consumers here are exactly two, and neither touches a person's capability record:
         *
         *   AuditLogProjector   the audit trail of the completion.
         *   AchievementAwarder  the badge for finishing a course. A badge is not competency evidence (it moves no level, writes no evidence row, proposes no rating), so it may
         *                       follow a lessons-only completion; it checks the same criteria it checks for course.completed.
         *
         * NOT here, on purpose: CertificateIssuer (a certificate certifies an assessment), CapabilityEvidenceProjector (evidence), NotificationDispatcher (nothing to tell: the
         * learner is already on the screen that completed it). Adding any of them is a decision about competency evidence and belongs to the owner, not to this list.
         */
        'course.lessons_completed' => [
            'AchievementAwarder'          => self::REACTOR,
            'AuditLogProjector'           => self::PROJECTOR,
        ],
        /*
         * S2 (9 Dec 2026, owner decision D1). Recorded ONCE per version by App\Services\Lms\CourseVersions when a material change to a course is published (lessons added, removed, reordered
         * or retitled, or the assessment paper or its questions changed): the version, the change note, the effect on people who already completed the course (none | refresher | require)
         * and how many were re-opened. Audit trail only, on purpose: the people a `require` re-opens see the course in My Learning and Assignments, and telling them by inbox or e-mail needs a
         * recipient rule and a template, which is a separate decision. No reactor, no competency evidence, no certificate.
         */
        'course.version_published' => [
            'AuditLogProjector'           => self::PROJECTOR,
        ],
        // X-06 deferred this; X-11 UN-DEFERS it. CertificateIssuer now emits it,
        // and the certificate row it announces exists before the emit happens.
        'certification.issued' => [
            'CapabilityEvidenceProjector' => self::PROJECTOR,
            'NotificationDispatcher'      => self::REACTOR,
        ],
        'certification.expiring' => [
            'NotificationDispatcher'      => self::REACTOR,
            'RemediationRecommender'      => self::REACTOR,
        ],

        /*
         * PL5 (7 Dec 2026). Emitted by the second sweep of `certifications:scan-expiry` once a credential's valid-until date has passed, one event per
         * credential per date (App\Support\Competency\CredentialExpired). The recipient is the holder, a stored fact on the row; in-app only (no e-mail
         * template is seeded). No RemediationRecommender: assigning a renewal course to a credential that has already lapsed is a separate decision.
         */
        'certification.expired' => [
            'NotificationDispatcher'      => self::REACTOR,
            'AuditLogProjector'           => self::PROJECTOR,
        ],

        /*
         * PL5. Emitted by `competency:scan-overdue-plans`, one event per plan per due date (App\Support\Competency\PlanOverdue). The recipient is the
         * plan's own person, and the named approver only while the plan still waits for approval - both stored facts on the plan row. In-app only.
         */
        'development_plan.overdue' => [
            'NotificationDispatcher'      => self::REACTOR,
            'AuditLogProjector'           => self::PROJECTOR,
        ],

        /*
         * PL5. Recorded by App\Support\Competency\RatingRequested::announce() when an assessment is launched with an assessor named (the call is one line in
         * AssessmentController::store, added by the lead; until then nothing emits it). The recipient is the assessor, a stored fact on the assessment row.
         * In-app only.
         */
        'assessment.requested' => [
            'NotificationDispatcher'      => self::REACTOR,
            'AuditLogProjector'           => self::PROJECTOR,
        ],

        /*
         * EV-B (Scenario B, 7 Dec 2026). Recorded by App\Services\Lms\CourseAlerts: `lms.assessment_missing` when a course with lessons has no valid assessment (to the organisation's
         * administrators and HR, once per raise; one digest for a first sweep) and `lms.assessment_ready` when it gets one (to each learner who was waiting, once). Both IN-APP ONLY.
         */
        'lms.assessment_missing' => [
            'NotificationDispatcher'      => self::REACTOR,
            'AuditLogProjector'           => self::PROJECTOR,
        ],
        'lms.assessment_ready' => [
            'NotificationDispatcher'      => self::REACTOR,
            'AuditLogProjector'           => self::PROJECTOR,
        ],
        'employee.role_assigned' => [
            // X-12: MandatoryLearningAssigner ABSORBED into LearningAssigner.
            // They differed only in where the course list came from, and two
            // classes meant two places to get idempotency wrong.
            'LearningAssigner'            => self::REACTOR,
            // Phase 8, item 4 - Hierarchy extended to the Person level.
            // jobrole_id already rides this event from all four emitters (hire,
            // directory edit, promotion, transfer); this adds the graph as a
            // second, independent consumer rather than opening a new write path.
            'Neo4jProjector'              => self::PROJECTOR,
        ],
        'employee.offboarded' => [
            'NotificationDispatcher'      => self::REACTOR,
        ],
        'development_plan.approved' => [
            'LearningAssigner'            => self::REACTOR,
            'NotificationDispatcher'      => self::REACTOR,
        ],
        'rights.changed' => [
            'AuditLogProjector'           => self::PROJECTOR,
            'NotificationDispatcher'      => self::REACTOR,
        ],

        /*
         * HRIT payroll. The module's first event of any kind - leave gained
         * three in Sprint 7 and payroll had none, so a corrected payslip left
         * no trace of what it used to say.
         *
         * Emitted when a re-save collapses duplicate rows for one employee-month,
         * carrying the complete before-image of every row it removes. A soft
         * delete would have been the obvious trace and is unusable here: NULLs
         * are distinct in a MariaDB UNIQUE key, so tombstones would defeat the
         * index that stops the duplicates recurring.
         *
         * AuditLogProjector is the consumer - it handles() every type, so this
         * reaches g2g_audit_log with no new wiring. Listed explicitly anyway,
         * because "which consumer" is the question this file exists to answer.
         */
        'payroll.payslip.superseded' => [
            'AuditLogProjector'           => self::PROJECTOR,
        ],

        /*
         * HRIT leave, added in Sprint 7 (F-128).
         *
         * These three were not in NOT_NOTIFIED, because nobody had ever taken a
         * decision about them - the HRIT module simply had no events at all.
         *
         * They ship now rather than earlier for a reason worth recording.
         * RecipientResolver's rule is that a notification whose only plausible
         * recipient is "the employee's manager" is DEFERRED, because there is no
         * org chart to resolve one from. That was true until Sprint 6:
         * hrms_leave_approval_steps now names the exact role that must decide
         * each request, so "who is waiting on this" is a stored fact rather than
         * a guess. The chain built to ENFORCE approvals is what made approval
         * notifications deliverable.
         */
        /*
         * HRIT attendance, added in Phase 10.
         *
         * Attendance was the last HRIT area emitting nothing: leave got a trail in
         * Sprint 7 and payroll in Sprint 9, so the release gate's
         * "Error handling + audit trail" line could not close on attendance alone.
         *
         * PROJECTOR-only, and that is the deliberate part. An approved
         * regularisation OVERWRITES punchin_time and punchout_time on an existing
         * row, and payroll reads timestamp_diff off that row - so before this,
         * a corrected day changed somebody's pay with no record of what it used to
         * say. attendance.corrected carries the before-image for exactly that.
         *
         * No NotificationDispatcher. Telling the applicant their correction landed
         * is a reasonable thing to want and a separate decision with its own
         * recipient question; it is not smuggled in behind an audit-trail change.
         */
        'attendance.regularisation.decided' => [
            'AuditLogProjector'           => self::PROJECTOR,
        ],
        'attendance.corrected' => [
            'AuditLogProjector'           => self::PROJECTOR,
        ],

        'leave.submitted' => [
            'NotificationDispatcher'      => self::REACTOR,
        ],
        'leave.decided' => [
            'NotificationDispatcher'      => self::REACTOR,
        ],
        'leave.escalated' => [
            'NotificationDispatcher'      => self::REACTOR,
        ],

        /*
         * Sales & Marketing gap-closure, Wave 6. Emitted by
         * App\Domain\Crm\Support\TicketSlaEscalator (the hourly
         * crm:tickets-escalate-sla sweep) the first time a ticket breaches
         * its SLA with no response - the recipient is the ticket's own
         * assignee plus, where an admin configured one, a named escalation
         * contact for that priority. Both are a stored fact on the ticket/
         * policy row at the moment this fires, not an inferred manager -
         * same named-recipient standard every event in this file is held to.
         */
        'ticket.sla_breached' => [
            'NotificationDispatcher'      => self::REACTOR,
        ],

        /*
         * Round 2 Platform Services. Emitted by SchedulerController::runNow() when an
         * administrator manually runs a tenant-scoped task and it fails.
         *
         * AuditLogProjector-only, same reasoning as payroll.payslip.superseded: this
         * event exists purely so the failure lands in g2g_audit_log, not to trigger a
         * reaction. It is deliberately NOT emitted from the routes/console.php scheduled
         * hooks themselves - EventRecorder::record() refuses a request with no tenant,
         * and a scheduled pass has none to attribute a failure to. g2g_platform_task_runs
         * (see TaskRunLedger) is the estate-wide record; this is the tenant-attributed one,
         * raised only when a tenant genuinely triggered the run.
         */
        'platform.scheduler.task_run_failed' => [
            'AuditLogProjector'           => self::PROJECTOR,
        ],

        /*
         * Platform Services > Workflows and Schedules (WS-021). Recorded by ApprovalEngine::chainFor() when an ACTIVE approval chain governs a point but yields no steps
         * (one step it cannot honour voids the whole chain, and the record then goes through as if nobody had configured one). AuditLogProjector-only: it exists so a
         * voided chain is visible in g2g_audit_log, not to trigger a reaction. The engine records it after the outcome is decided and swallows a failure to record.
         */
        'platform.approval.chain_voided' => [
            'AuditLogProjector'           => self::PROJECTOR,
        ],

        /*
         * GTM & Revenue. Every gtm.* event the module records (App\Domain\Gtm\GtmEvents holds the same list;
         * tests/Unit/Gtm/GtmEventsTest fails if the two differ). All are projected into g2g_audit_log by
         * AuditLogProjector. The ones a workflow may start from are ALSO delivered to GtmWorkflowRunner, a reactor driven by
         * the existing events:react command; workflow.* events are never triggerable, so a workflow cannot trigger itself.
         */
        // CRM lead automation: recorded by LeadFactory::create() for every new lead, whichever path made it. Delivered to the
        // same GtmWorkflowRunner reactor (GtmEvents lists it as triggerable), so no second automation loop exists.
        'crm.lead.created' => ['AuditLogProjector' => self::PROJECTOR, 'GtmWorkflowRunner' => self::REACTOR],
        'crm.lead.qualified' => ['AuditLogProjector' => self::PROJECTOR, 'GtmWorkflowRunner' => self::REACTOR],
        'crm.lead.converted' => ['AuditLogProjector' => self::PROJECTOR, 'GtmWorkflowRunner' => self::REACTOR],
        'crm.lead.ready' => ['AuditLogProjector' => self::PROJECTOR, 'GtmWorkflowRunner' => self::REACTOR],
        // Notifies the lead's owner as well (a customer answered: a person has to look).
        'crm.quote.created' => ['AuditLogProjector' => self::PROJECTOR, 'GtmWorkflowRunner' => self::REACTOR],
        'crm.quote.stage_changed' => ['AuditLogProjector' => self::PROJECTOR, 'GtmWorkflowRunner' => self::REACTOR],
        'crm.sales_order.created' => ['AuditLogProjector' => self::PROJECTOR, 'GtmWorkflowRunner' => self::REACTOR],
        'crm.sales_order.stage_changed' => ['AuditLogProjector' => self::PROJECTOR, 'GtmWorkflowRunner' => self::REACTOR],
        'crm.invoice.created' => ['AuditLogProjector' => self::PROJECTOR, 'GtmWorkflowRunner' => self::REACTOR],
        'crm.invoice.stage_changed' => ['AuditLogProjector' => self::PROJECTOR, 'GtmWorkflowRunner' => self::REACTOR],
        'crm.invoice.paid' => ['AuditLogProjector' => self::PROJECTOR, 'GtmWorkflowRunner' => self::REACTOR],
        // Notifies the invoice's owner (a balance is past due: a person has to chase it).
        'crm.invoice.overdue' => ['AuditLogProjector' => self::PROJECTOR, 'GtmWorkflowRunner' => self::REACTOR, 'NotificationDispatcher' => self::REACTOR],
        // Tells the ticket's assignee that onboarding work has landed on them.
        'crm.ticket.created' => ['AuditLogProjector' => self::PROJECTOR, 'NotificationDispatcher' => self::REACTOR],
        'crm.lead.replied' => ['AuditLogProjector' => self::PROJECTOR, 'GtmWorkflowRunner' => self::REACTOR, 'NotificationDispatcher' => self::REACTOR],
        'crm.opportunity.created' => ['AuditLogProjector' => self::PROJECTOR, 'GtmWorkflowRunner' => self::REACTOR],
        'crm.opportunity.stage_changed' => ['AuditLogProjector' => self::PROJECTOR, 'GtmWorkflowRunner' => self::REACTOR],
        'crm.opportunity.customer_converted' => ['AuditLogProjector' => self::PROJECTOR],
        'crm.opportunity.inactive' => ['AuditLogProjector' => self::PROJECTOR, 'GtmWorkflowRunner' => self::REACTOR, 'NotificationDispatcher' => self::REACTOR],
        'crm.opportunity.overdue' => ['AuditLogProjector' => self::PROJECTOR, 'GtmWorkflowRunner' => self::REACTOR, 'NotificationDispatcher' => self::REACTOR],
        'crm.lead.reply_classified' => ['AuditLogProjector' => self::PROJECTOR, 'GtmWorkflowRunner' => self::REACTOR],
        'crm.lead.meeting_proposed' => ['AuditLogProjector' => self::PROJECTOR, 'GtmWorkflowRunner' => self::REACTOR],
        'crm.lead.related_transferred' => ['AuditLogProjector' => self::PROJECTOR],
        'crm.lead.meeting_booked' => ['AuditLogProjector' => self::PROJECTOR],
        'gtm.account.updated' => ['AuditLogProjector' => self::PROJECTOR, 'GtmWorkflowRunner' => self::REACTOR],
        'gtm.contact.unsubscribed' => ['AuditLogProjector' => self::PROJECTOR, 'GtmWorkflowRunner' => self::REACTOR],
        'gtm.contact.replied' => ['AuditLogProjector' => self::PROJECTOR, 'GtmWorkflowRunner' => self::REACTOR],
        'gtm.contact.bounced' => ['AuditLogProjector' => self::PROJECTOR, 'GtmWorkflowRunner' => self::REACTOR],
        'gtm.activity.logged' => ['AuditLogProjector' => self::PROJECTOR],
        'gtm.playbook.created' => ['AuditLogProjector' => self::PROJECTOR],
        'gtm.playbook.updated' => ['AuditLogProjector' => self::PROJECTOR],
        'gtm.playbook.restored' => ['AuditLogProjector' => self::PROJECTOR],
        'gtm.playbook.customised' => ['AuditLogProjector' => self::PROJECTOR],
        'gtm.playbook.archived' => ['AuditLogProjector' => self::PROJECTOR],
        'gtm.agent.run' => ['AuditLogProjector' => self::PROJECTOR],
        'gtm.deal.created' => ['AuditLogProjector' => self::PROJECTOR, 'GtmWorkflowRunner' => self::REACTOR],
        'gtm.deal.updated' => ['AuditLogProjector' => self::PROJECTOR],
        'gtm.deal.stage_changed' => ['AuditLogProjector' => self::PROJECTOR, 'GtmWorkflowRunner' => self::REACTOR],
        'gtm.deal.deleted' => ['AuditLogProjector' => self::PROJECTOR],
        'gtm.deal.scored' => ['AuditLogProjector' => self::PROJECTOR, 'GtmWorkflowRunner' => self::REACTOR],
        'gtm.deal.discovery_analysed' => ['AuditLogProjector' => self::PROJECTOR],
        'gtm.deal.converted_to_crm' => ['AuditLogProjector' => self::PROJECTOR],
        'gtm.deal.health_flagged' => ['AuditLogProjector' => self::PROJECTOR, 'GtmWorkflowRunner' => self::REACTOR],
        'gtm.outreach.created' => ['AuditLogProjector' => self::PROJECTOR],
        'gtm.outreach.updated' => ['AuditLogProjector' => self::PROJECTOR],
        'gtm.outreach.submitted' => ['AuditLogProjector' => self::PROJECTOR],
        'gtm.outreach.approved' => ['AuditLogProjector' => self::PROJECTOR, 'GtmWorkflowRunner' => self::REACTOR],
        'gtm.outreach.approval_invalidated' => ['AuditLogProjector' => self::PROJECTOR],
        'gtm.outreach.scheduled' => ['AuditLogProjector' => self::PROJECTOR],
        'gtm.outreach.rejected' => ['AuditLogProjector' => self::PROJECTOR],
        'gtm.outreach.cancelled' => ['AuditLogProjector' => self::PROJECTOR],
        'gtm.outreach.call_booked' => ['AuditLogProjector' => self::PROJECTOR],
        'gtm.outreach.call_cancelled' => ['AuditLogProjector' => self::PROJECTOR],
        'gtm.outreach.call_cancel_mail' => ['AuditLogProjector' => self::PROJECTOR],
        'gtm.outreach.sent' => ['AuditLogProjector' => self::PROJECTOR, 'GtmWorkflowRunner' => self::REACTOR],
        'gtm.outreach.send_failed' => ['AuditLogProjector' => self::PROJECTOR],
        'gtm.outreach.direct_send_started' => ['AuditLogProjector' => self::PROJECTOR],
        'gtm.outreach.direct_sent' => ['AuditLogProjector' => self::PROJECTOR],
        'gtm.outreach.direct_send_failed' => ['AuditLogProjector' => self::PROJECTOR],
        'gtm.inbound.received' => ['AuditLogProjector' => self::PROJECTOR],
        'gtm.suppression.added' => ['AuditLogProjector' => self::PROJECTOR],
        'gtm.suppression.removed' => ['AuditLogProjector' => self::PROJECTOR],
        'gtm.segment.created' => ['AuditLogProjector' => self::PROJECTOR],
        'gtm.segment.updated' => ['AuditLogProjector' => self::PROJECTOR],
        'gtm.segment.deleted' => ['AuditLogProjector' => self::PROJECTOR],
        'gtm.campaign.created' => ['AuditLogProjector' => self::PROJECTOR],
        'gtm.campaign.updated' => ['AuditLogProjector' => self::PROJECTOR],
        'gtm.campaign.status_changed' => ['AuditLogProjector' => self::PROJECTOR],
        'gtm.campaign.members_added' => ['AuditLogProjector' => self::PROJECTOR],
        'gtm.workflow.created' => ['AuditLogProjector' => self::PROJECTOR],
        'gtm.workflow.updated' => ['AuditLogProjector' => self::PROJECTOR],
        'gtm.workflow.status_changed' => ['AuditLogProjector' => self::PROJECTOR],
        'gtm.workflow.run_completed' => ['AuditLogProjector' => self::PROJECTOR],
        'gtm.workflow.run_failed' => ['AuditLogProjector' => self::PROJECTOR],
        'gtm.workflow.run_decided' => ['AuditLogProjector' => self::PROJECTOR],
        'gtm.report.exported' => ['AuditLogProjector' => self::PROJECTOR],

        /*
         * Signals front door (agentic CRM slice 2). One event per decision a person makes on a signal, written by App\Domain\Signals\Review\SignalAudit
         * in the same transaction as the decision's history row (g2g_signal_reviews), so the two cannot disagree. PROJECTOR only, like
         * crm.lead.meeting_booked: nothing reacts to a decision yet; the event is the trail of who decided what and why.
         * What the screens call "Contacted" is stored as the follow_up decision and recorded as `contacted`.
         */
        'signals.opportunity.reviewed' => ['AuditLogProjector' => self::PROJECTOR],
        'signals.opportunity.dismissed' => ['AuditLogProjector' => self::PROJECTOR],
        'signals.opportunity.contacted' => ['AuditLogProjector' => self::PROJECTOR],
        'signals.opportunity.reopened' => ['AuditLogProjector' => self::PROJECTOR],
        'signals.opportunity.promoted' => ['AuditLogProjector' => self::PROJECTOR],
        'signals.opportunity.converted' => ['AuditLogProjector' => self::PROJECTOR],

        /*
         * Agent gateway (agentic CRM slice 7, thin: the Organisation agent), written by App\Domain\AgentGateway\AgentEvents. PROJECTOR only: nothing reacts
         * to an agent's run or decision yet; the events are the audit trail of what the agent did, who accepted or dismissed what, and what was applied.
         * The idempotency key of each carries the run or proposal id, so one run / one proposal makes one event of each kind and a coarser key can never lose one.
         */
        'agent.run.finished' => ['AuditLogProjector' => self::PROJECTOR],
        'agent.proposal.decided' => ['AuditLogProjector' => self::PROJECTOR],
        'agent.action.applied' => ['AuditLogProjector' => self::PROJECTOR],
        // An administrator changed how much the agent may do alone, or switched it off for the organisation (S7b). Its key carries the audit row of that
        // very change, because a setting is changed many times and a key naming the setting would lose every change after the first.
        'agent.autonomy.changed' => ['AuditLogProjector' => self::PROJECTOR],

        /*
         * Approved product claims (slice 10, written by App\Domain\OutreachGate\ProductClaims). PROJECTOR only: nothing reacts to a claim being proposed, approved or
         * retired; the events are the audit trail of who said what about a product. `proposed` has one event per claim; `decided` has one per decision and its key
         * carries a unique stamp, because a claim can be approved, retired and approved again.
         */
        'outreach.claim.proposed' => ['AuditLogProjector' => self::PROJECTOR],
        'outreach.claim.decided' => ['AuditLogProjector' => self::PROJECTOR],

        /*
         * The product pair review (slice 15, track P2-D), written by App\Domain\ProductMaster\ProductMerger and `product-master:unify`. PROJECTOR only: nothing reacts to a
         * merge; the events are the audit trail of which two records a person said were the same product, whose name was kept, what moved, and who undid it. Every key
         * carries a unique stamp, because a pair can be merged, undone and merged again, and a key naming only the pair would lose the second event.
         */
        'product.merged' => ['AuditLogProjector' => self::PROJECTOR],
        'product.match_decided' => ['AuditLogProjector' => self::PROJECTOR],
        'product.merge_undone' => ['AuditLogProjector' => self::PROJECTOR],

        /*
         * Contact facts ledger (agentic CRM slice 4), written by App\Domain\Facts\FactEvents. PROJECTOR only: nothing reacts to a proposed or decided fact yet;
         * the events are the trail of what was proposed, by whom, with what score, and who accepted or dismissed it. A fact is proposed once and decided
         * once, so the idempotency key of each (type, tenant, fact id) names exactly one event.
         */
        'fact.proposed' => ['AuditLogProjector' => self::PROJECTOR],
        'fact.decided' => ['AuditLogProjector' => self::PROJECTOR],

        /*
         * Recruitment into Workflows (finish run, 24 Dec 2026, decision D11). Written by App\Services\Talent\RecruitmentEvents where hiring moves: a candidate's stage changes, an interview is
         * scheduled or cancelled, an offer is sent, accepted or declined, a step of a requisition's approval is decided. PROJECTOR only, and NO NotificationDispatcher on purpose: nobody is
         * told by a notice about these seven (NotificationDispatcher::NOTIFIES does not list them, and a test fails if it ever does); what listens is a WORKFLOW that somebody builds
         * (Platform Services > Workflows; the triggers are declared in Domain/Automation/Registry/Providers/TalentProvider.php and read by the automation intake, which is a consumer of its own
         * and not part of this catalogue). The payload holds ids and plain words, never a name, an address, a salary or a note.
         *
         * The same seven names are TYPED AUDIT LINES too (Domain/Audit/Catalogue/Recruitment.php, for the first four and the last; `offer_sent` and `offer_declined` read as generic lines):
         * one row serves both, because two rows of one type would start a workflow twice. RecruitmentEvents writes that row, with the status before and after, in the caller's own transaction;
         * for the schedule and the cancel of an interview, whose line the floor always writes, it hands its facts to the floor's own line instead.
         */
        'recruitment.application_stage_changed' => ['AuditLogProjector' => self::PROJECTOR],
        'recruitment.interview_scheduled' => ['AuditLogProjector' => self::PROJECTOR],
        'recruitment.interview_cancelled' => ['AuditLogProjector' => self::PROJECTOR],
        'recruitment.offer_sent' => ['AuditLogProjector' => self::PROJECTOR],
        'recruitment.offer_accepted' => ['AuditLogProjector' => self::PROJECTOR],
        'recruitment.offer_declined' => ['AuditLogProjector' => self::PROJECTOR],
        'recruitment.requisition_decided' => ['AuditLogProjector' => self::PROJECTOR],
    ];

    /**
     * Events that FAILED the named-consumer test, with the reason - kept visible
     * so nobody re-proposes them as an oversight.
     *
     * `trigger` is what makes a deferred event enable-able. `null` means dropped,
     * not deferred: there is nothing to wait for.
     */
    public const NOT_SHIPPED = [
        // RECLASSIFIED 2026-08-11: DEFERRED -> DEFERRED_INDEFINITELY.
        //
        // `task_hygiene` was written as a condition that would plausibly be met.
        // Re-measured: 2,088 of 2,271 tasks overdue - 91.9%. IT IS NOT DRIFTING
        // TOWARD FIRING. A gate at 91.9% is not "not yet"; it is "probably never"
        // unless the way this product is used changes.
        //
        // The distinction matters because a trigger that plausibly fires belongs
        // in a schedule somebody re-reads, and one that does not belongs in a
        // record of decisions. Mixing them makes the schedule untrustworthy.
        'task.assigned' => [
            'verdict' => 'DEFERRED_INDEFINITELY',
            'trigger' => 'readiness gate: task_hygiene - measured 91.9% overdue, NOT drifting toward firing',
            'reason'  => 'The only plausible consumer is a notification, and 2,271 tasks at 99% overdue would make it noise before it was useful.',
        ],
        'task.overdue' => [
            'verdict' => 'DEFERRED_INDEFINITELY',
            'trigger' => 'readiness gate: task_hygiene - measured 91.9% overdue, NOT drifting toward firing',
            'reason'  => 'Would fire 2,245 times today. Same gate as F4 (M1). G-TASK-03 measured the same condition from the STATE side: 4 in-progress and 1 on-hold across 2,271 tasks. Two independent measurements, one conclusion - the workflow is not being used.',
        ],
        'task.completed' => [
            'verdict' => 'DROPPED',
            'trigger' => null,
            'reason'  => 'No consumer DOES anything. Completion without approval is not a capability signal, and approval already emits its own event.',
        ],
        // ─── MOVED HERE BY G-EVT-01, NOT DROPPED ON MERIT ───────────────────
        // Each had exactly one consumer and that consumer did not exist.
        // Removing the paper reactor left the event with nobody, which is the
        // named-consumer test. The trigger says what brings each back.
        //
        // FILED WRONG ONCE: these first went into NOT_NOTIFIED, which records
        // dropped NOTIFICATIONS. An event with no consumer is not a notification
        // decision, and putting it there would have said something untrue about
        // a decision nobody took. NOT_SHIPPED is the list for events.
        //
        // 'task.reopened' WAS HERE and is now back in SHIPPED: its trigger said
        // "CapabilityEvidenceProjector is built", and it now is. Left as a
        // comment rather than deleted so the deferral and its resolution stay
        // visible together - same treatment as certification.issued.
        //
        // 'employee.hired' WAS HERE and is now SHIPPED. Its trigger said
        // "OnboardingLauncher is built (X-14)", and it now is:
        // App\Services\Events\OnboardingLauncher creates the onboarding journey
        // from the hire's offer_id and is registered in ReactEvents::REACTORS.
        // Left as a comment rather than deleted so the deferral and its
        // resolution stay visible together - the same treatment task.reopened
        // and certification.issued already have.
        'readiness_gate.changed' => [
            'verdict' => 'DEFERRED',
            'trigger' => 'CORRECTED 2026-08-11. X-07 is DONE - the gates compute, the acknowledgement path works, and CompetencyGapController now ENFORCES capability_coverage. The remaining condition is not the state, it is the READER: a reactor needs someone to react FOR. Trigger is now "more features enforce gates, then X-15" - building the applier before that is building the consumer of an event before anything consumes the applier own output, which is how FeatureGateApplier became a paper reactor to begin with.',
            'reason'  => 'Its only declared consumer, FeatureGateApplier, was never written. G-EVT-01. Its NOTIFICATION is separately DROPPED - see NOT_NOTIFIED, re-taken on the surviving clause.',
        ],
        'competency.gap_detected' => [
            'verdict' => 'DROPPED',
            'trigger' => null,
            'reason'  => 'Gaps are DERIVED, not a state change. The gap is a query, not an event; emitting one per recompute would flood the store with the same standing gap.',
        ],
    ];

    /**
     * X-06 — THE NAMED-CONSUMER TEST APPLIED TO NOTIFICATIONS SPECIFICALLY.
     *
     * The test the events themselves passed was "does any consumer DO something".
     * A notification has a stricter one, because its consumer is a PERSON:
     *
     *     WHO receives it, HOW do we find them, and WHAT do they do about it?
     *
     * Three of the nine events NotificationDispatcher used to claim cannot answer
     * all three. They are recorded here rather than quietly dropped, with the
     * trigger that would let them back in.
     */
    public const NOT_NOTIFIED = [
        'capability.flag_raised' => [
            'verdict'   => 'DEFERRED',
            'recipient' => "the employee's manager",
            'trigger'   => 'an employee->manager edge that resolves',
            'reason'    => 'MEASURED: tbluser.reporting_manager_id is populated on 0 of 387 rows, and supervisor_opt is a flag (4 Supervisor / 57 Subordinate) with no edge between the two. Every other manager column in the schema belongs to a CASE, not to a person. A flag is an ESCALATION; redirecting it to the employee would change what it means, and that is a product decision, not a build one.',
        ],
        // 'certification.issued' WAS HERE. X-11 shipped, so its trigger fired and
        // it moved back into NOTIFIES. Left as a comment rather than deleted so
        // the deferral and its resolution stay visible together.
        // THE EVENT ITSELF is also unshipped now: FeatureGateApplier was its only
        // consumer. X-07 must build the readiness_gate STATE before a reactor has
        // anything to gate; X-15 follows X-07, not the reverse. The plan had that
        // ordering backwards.
        'readiness_gate.changed' => [
            'verdict'   => 'DROPPED',
            'recipient' => null,
            'trigger'   => null,
            'reason'    => 'RE-TAKEN 2026-08-11 (G-EVT-01). The original drop rested on TWO clauses and the first was false: "FeatureGateApplier already applies the change" - there is no such class, so nothing applied anything. Decided again on the SURVIVING clause alone: no human does anything on being told a gate moved, which makes the notification an announcement rather than a message. THE VERDICT IS UNCHANGED AND THE REASON IS NOT. It now rests on one clause that is true instead of two, one of which was invented.',
            'verdict_history' => 'DROPPED (X-06, on a false premise) -> DROPPED (G-EVT-01, on the surviving clause)',
        ],
    ];

    /**
     * Consumers whose dispatch ledger is PERMANENT and survives every rebuild.
     */
    public static function reactors(): array
    {
        $out = [];
        foreach (self::SHIPPED as $consumers) {
            foreach ($consumers as $name => $kind) {
                if ($kind === self::REACTOR) $out[$name] = true;
            }
        }
        ksort($out);
        return array_keys($out);
    }

    public static function projectors(): array
    {
        $out = [];
        foreach (self::SHIPPED as $consumers) {
            foreach ($consumers as $name => $kind) {
                if ($kind === self::PROJECTOR) $out[$name] = true;
            }
        }
        ksort($out);
        return array_keys($out);
    }

    /**
     * @return array<int,string> violations; empty means the catalogue is coherent
     */
    /**
     * Resolve a declared consumer name to its fully-qualified class, or null.
     *
     * NOT a bare class_exists() on this namespace. The first version of this
     * check hardcoded App\Services\Events\ and reported four false absences -
     * ProficiencyService is real and lives in App\Services\Competency. A consumer
     * is not obliged to live beside the catalogue that names it (R26: the first
     * red was partly the check).
     */
    public static function resolveConsumer(string $name): ?string
    {
        foreach (['App\\Services\\Events\\', 'App\\Services\\Competency\\', 'App\\Services\\'] as $ns) {
            if (class_exists($ns . $name)) return $ns . $name;
        }
        return null;
    }

    public static function assertInvariants(): array
    {
        $errors = [];

        foreach (self::SHIPPED as $event => $consumers) {
            if ($consumers === []) {
                $errors[] = "NAMED-CONSUMER TEST: '$event' has no consumer - it is a slower log.";
                continue;
            }
            foreach ($consumers as $name => $kind) {
                // G-EVT-01. A DECLARED CONSUMER MUST RESOLVE TO A CLASS.
                //
                // This is the gap that let ELEVEN declarations through, naming six
                // classes that were never written. Every other invariant here
                // checks the SHAPE of a declaration - kinds, notification rules -
                // and none of them ever asked whether the name refers to anything.
                // A PAPER REACTOR PASSED EVERY CHECK IN THIS METHOD.
                //
                // It is not cosmetic: X-06 removed a notification because
                // "FeatureGateApplier already does it", and that class did not
                // exist. This list is the authority on what shipped, and the rest
                // of the phase quotes it.
                //
                // Consumers are NOT required to live in this namespace -
                // ProficiencyService is in App\Services\Competency - so resolution
                // tries the siblings first and then the known homes. A name that
                // resolves nowhere is the error.
                $fqcn = self::resolveConsumer($name);
                if (!$fqcn) {
                    $errors[] = "ABSENT CONSUMER: '$event' -> '$name' resolves to no class. "
                        . "Declare it only when it exists; until then it belongs in NOT_SHIPPED.";
                } elseif (!method_exists($fqcn, 'handles')
                          || !method_exists($fqcn, $kind === self::PROJECTOR ? 'project' : 'dispatch')) {
                    // G-EVT-03. RESOLVING IS NOT THE SAME AS BEING A CONSUMER.
                    //
                    // ProficiencyService was declared PROJECTOR on four events and
                    // is a query service with one method, rollUp(). The class
                    // existed, so the resolution check passed, and nothing in the
                    // event path had ever called it.
                    //
                    // A consumer must expose project() (projector) or handle()
                    // (reactor). This is a SHAPE test, not a behaviour test - it
                    // cannot tell whether the method does the right thing, only
                    // that the class is the kind of thing that could.
                    $errors[] = "NOT A CONSUMER: '$event' -> '$name' resolves to $fqcn, which has "
                        . "neither project() nor handle(). A class that resolves is not thereby a consumer.";
                }
                if (!in_array($kind, [self::PROJECTOR, self::REACTOR], true)) {
                    $errors[] = "KIND: '$event' -> '$name' has kind '" . var_export($kind, true) . "'; must be P or R.";
                }
            }
        }

        // A name must not be a projector in one place and a reactor in another:
        // replay safety is a property of the CONSUMER, not of the pairing.
        $seen = [];
        foreach (self::SHIPPED as $event => $consumers) {
            foreach ($consumers as $name => $kind) {
                if (isset($seen[$name]) && $seen[$name] !== $kind) {
                    $errors[] = "SPLIT KIND: '$name' is {$seen[$name]} elsewhere and $kind on '$event'. A consumer is replayable or it is not.";
                }
                $seen[$name] = $kind;
            }
        }

        // ── LIST MEMBERSHIP. G-EVT-01's SECOND LESSON. ──────────────────────
        //
        // The resolution check above asks whether a declared consumer RESOLVES.
        // It does not ask whether an entry is in the RIGHT LIST, and those are
        // different questions: `employee.hired` was filed in NOT_NOTIFIED, which
        // records dropped NOTIFICATIONS, when what had happened was that the
        // EVENT lost its only consumer. Every invariant here passed, because the
        // entry was well-formed - it was just filed against a decision nobody
        // took.
        //
        // SO A GREEN assertInvariants() DOES NOT MEAN "THE CATALOGUE IS
        // CORRECTLY FILED". It means every declaration is well-formed and every
        // name resolves. The two cheap membership rules are enforced below; the
        // judgement of whether a NOT_NOTIFIED entry describes a notification
        // decision or an event decision is NOT mechanised and cannot be read off
        // a green run.
        foreach (array_keys(self::NOT_SHIPPED) as $event) {
            if (isset(self::SHIPPED[$event])) {
                $errors[] = "DOUBLE-FILED: '$event' is in BOTH SHIPPED and NOT_SHIPPED. "
                    . "An event ships or it does not.";
            }
        }
        foreach (array_keys(self::NOT_NOTIFIED) as $event) {
            if (isset(self::NOT_SHIPPED[$event]) && !isset(self::SHIPPED[$event])) {
                // Legal but worth stating: readiness_gate.changed is deferred as
                // an EVENT and separately dropped as a NOTIFICATION, and its
                // entries cross-reference each other. Silence here would let an
                // accidental version of the same pair look identical.
                if (!str_contains((string) (self::NOT_SHIPPED[$event]['reason'] ?? ''), 'NOT_NOTIFIED')) {
                    $errors[] = "UNLINKED PAIR: '$event' is deferred as an event AND recorded as a "
                        . "dropped notification, but its NOT_SHIPPED reason does not reference the other. "
                        . "Two verdicts on one event must each say the other exists.";
                }
            }
        }

        foreach (self::NOT_SHIPPED as $event => $row) {
            if (in_array($row['verdict'], ['DEFERRED', 'DEFERRED_INDEFINITELY'], true) && empty($row['trigger'])) {
                $errors[] = "DEFERRED WITHOUT A TRIGGER: '$event' - nobody will remember to enable it.";
            }
        }

        foreach (self::NOT_NOTIFIED as $event => $row) {
            if (in_array($row['verdict'], ['DEFERRED', 'DEFERRED_INDEFINITELY'], true) && empty($row['trigger'])) {
                $errors[] = "NOT_NOTIFIED WITHOUT A TRIGGER: '$event' - nobody will remember to enable it.";
            }
            // A deferred notification must not still be wired up. This is the
            // check that stops the register and the code drifting apart.
            if (isset(self::SHIPPED[$event]['NotificationDispatcher'])) {
                $errors[] = "CONTRADICTION: '$event' is in NOT_NOTIFIED but NotificationDispatcher still consumes it.";
            }
        }

        // AND THE OTHER DIRECTION. An event the dispatcher notifies must be in the
        // catalogue as one of its events - otherwise the catalogue is describing a
        // system that no longer exists.
        foreach (NotificationDispatcher::NOTIFIES as $event) {
            if (!isset(self::SHIPPED[$event])) {
                $errors[] = "UNKNOWN EVENT NOTIFIED: NotificationDispatcher sends on '$event', which is not a shipped event.";
            } elseif (!isset(self::SHIPPED[$event]['NotificationDispatcher'])) {
                $errors[] = "UNDECLARED CONSUMER: NotificationDispatcher sends on '$event' but is not listed as its consumer.";
            }
        }

        return $errors;
    }
}
