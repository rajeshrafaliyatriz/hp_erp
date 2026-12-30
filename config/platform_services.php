<?php

/*
|--------------------------------------------------------------------------
| Platform services registry — modules, components, and what each offers
|--------------------------------------------------------------------------
|
| THE ONE IDEA. Every configurable thing is addressed as `module.component`.
| `hrms` is a module; `hrms.leave` is a component. Under a component sit the things
| the platform services configure:
|
|   `hrms.leave.approval`      a workflow point
|   `events.project`           a scheduled task
|
| WHY THIS FILE IS THE SOURCE OF TRUTH AND NOT THE FRONTEND.
| The screens must not be able to offer a setting the backend has no hook for, and the
| API must refuse a key nobody declared. Both follow from the catalogue living here and
| being served at GET /api/platform/registry. A port of this list into TypeScript was
| considered and rejected: two copies of a contract drift, and the copy that drifts is
| always the one doing the validating.
|
| WHY A DECLARED REGISTRY AND NOT THE LIVE MENU.
| `tblmenumaster_g2g` describes SCREENS A ROLE MAY OPEN. A screen is not a thing that
| needs a sign-off or runs on a timer. What these services configure is a component's
| BEHAVIOUR, and behaviour has to be declared by whoever builds the component. So a
| module appears here because somebody wrote it here, and a component gains a workflow
| point the day its owner adds one.
|
| THIS FILE GRANTS NOTHING. It names what exists, never who may change it. Access is
| `profile:admin` on the whole route group in routes/platform.php.
|
| NO CLOSURES, NO OBJECTS. `php artisan config:cache` serialises this file; a closure
| here makes that command fail, and the failure is confusing because everything works
| until somebody caches config on a deployment.
|
| ADDING TO IT. A new module needs an entry under `modules`; a new component needs one
| under `components` whose key starts with its module; a new workflow point needs one
| under `workflows` with a key starting with its component. Nothing else — no migration,
| no frontend change.
|
*/

// SCHEDULER_HOLD: comma separated task keys; absent = the default below; empty or `none` = hold nothing. See `scheduler_hold` further down.
$schedulerHold = strtolower(trim((string) env('SCHEDULER_HOLD', 'leave.escalate,documents.purge_trash,exit.apply_access_doors')));
$schedulerHold = ($schedulerHold === '' || $schedulerHold === 'none')
    ? []
    : array_values(array_unique(array_filter(array_map('trim', explode(',', $schedulerHold)), static fn ($key) => $key !== '')));

return [

    /*
    |--------------------------------------------------------------------------
    | Modules
    |--------------------------------------------------------------------------
    |
    | G2G's own, written from what this codebase actually has. These are deliberately
    | NOT LMS K-12's sixteen: that product's `fees`, `admissions` and `hostel` have no
    | counterpart here, and declaring them would offer settings for screens nobody can
    | open.
    |
    */
    'modules' => [
        'organization' => [
            'label' => 'Organisation',
            'description' => 'Departments, employees, roles and readiness.',
            'icon' => 'Building2',
        ],
        'hrms' => [
            'label' => 'HRMS',
            'description' => 'Attendance, leave and compliance.',
            'icon' => 'CalendarCheck',
        ],
        'talent' => [
            'label' => 'Talent',
            'description' => 'Recruitment, onboarding, performance and offboarding.',
            'icon' => 'Users',
        ],
        'lms' => [
            'label' => 'Learning',
            'description' => 'Courses, assessments and records.',
            'icon' => 'GraduationCap',
        ],
        'competency' => [
            'label' => 'Capability',
            'description' => 'Frameworks, assessments and certifications.',
            'icon' => 'Target',
        ],
        'task' => [
            'label' => 'Task management',
            'description' => 'Projects, tasks and execution evidence.',
            'icon' => 'ListChecks',
        ],
        'crm' => [
            'label' => 'Sales & Marketing',
            'description' => 'Leads, contacts, organizations, campaigns, opportunities, quotes, products and services.',
            'icon' => 'Handshake',
        ],
        'events' => [
            'label' => 'Platform',
            'description' => 'The event store and the jobs that drain it.',
            'icon' => 'Waypoints',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Components
    |--------------------------------------------------------------------------
    |
    | A component is the part of a module that owns a behaviour. The key must start
    | with its module's key — `PlatformRegistry::problems()` reports any that does not
    | rather than silently dropping it.
    |
    */
    'components' => [
        'organization.roles' => [
            'label' => 'Roles & access',
            'description' => 'Who may open which screen.',
        ],
        'organization.departments' => [
            'label' => 'Departments',
            'description' => 'The reporting structure.',
        ],
        'hrms.leave' => [
            'label' => 'Leave',
            'description' => 'Requests, balances and approvals.',
        ],
        'hrms.attendance' => [
            'label' => 'Attendance',
            'description' => 'Punches, regularisation and reports.',
        ],
        'talent.recruitment' => [
            'label' => 'Recruitment',
            'description' => 'Requisitions, candidates and offers.',
        ],
        'talent.onboarding' => [
            'label' => 'Onboarding',
            'description' => 'Journeys, tasks and documents for a new joiner.',
        ],
        'talent.offboarding' => [
            'label' => 'Offboarding',
            'description' => 'Exit cases and clearance.',
        ],
        'talent.mobility' => [
            'label' => 'Mobility',
            'description' => 'Internal moves and succession.',
        ],
        'lms.enrolment' => [
            'label' => 'Enrolment',
            'description' => 'Who is assigned which course.',
        ],
        'competency.assessment' => [
            'label' => 'Assessment',
            'description' => 'Capability ratings and their review.',
        ],
        'competency.certification' => [
            'label' => 'Certification',
            'description' => 'Issue, renewal and expiry.',
        ],
        'task.execution' => [
            'label' => 'Task execution',
            'description' => 'Submission, approval and evidence.',
        ],
        'events.store' => [
            'label' => 'Event store',
            'description' => 'Recording, projection and reaction.',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Workflow points
    |--------------------------------------------------------------------------
    |
    | A POINT IS NOT A CHAIN. A point is a place in the product where an action CAN
    | pause for a sign-off — that is ours, declared here. A chain is the ladder of
    | approvers a particular organisation puts at that point — that is theirs, stored in
    | `g2g_platform_workflows`. Most points will have no chain, and that is the thing an
    | administrator opens the screen to see.
    |
    | `subject` is what the record is called in an approval inbox, so a step can read
    | "approve this leave request" rather than "approve this record".
    |
    | `suggested_steps` is a starting ladder offered when somebody adds the first chain
    | at a point. It is a suggestion and never applied on its own.
    |
    */
    'workflows' => [
        'hrms.leave.approval' => [
            'label' => 'Leave approval',
            'description' => 'Sign-off before a leave request is granted.',
            'subject' => 'Leave request',

            /*
             * ═══════════════════════════════════════════════════════════════
             * THE ONLY POINT IN THIS LIST THAT IS ACTUALLY ENFORCED
             * ═══════════════════════════════════════════════════════════════
             *
             * `LeaveApprovalWorkflow::chainFor()` reads the chain in force here
             * and freezes it onto `hrms_leave_approval_steps` when a request is
             * submitted. Every decision, escalation and notification downstream
             * then reads those frozen rows.
             *
             * Every OTHER point below is declared and read by nothing. A chain
             * saved against one of them is a plan, not a gate — and the console
             * must say so rather than showing all eight with the same green pill.
             * That was the defect this key exists to close: a screen that claims
             * a sign-off which will not happen is worse than no screen.
             *
             * The class is named rather than a bare `true` so `problems()` can
             * report a point that claims enforcement by a class nobody kept.
             */
            'enforced_by' => \App\Services\Leave\LeaveApprovalWorkflow::class,
            'enforced_note' => 'Enforced when a request is submitted. Editing or deleting a chain '
                . 'does not change requests already in flight — they keep the ladder they '
                . 'were submitted under.',
            'suggested_steps' => [
                ['name' => 'Reporting manager', 'approver_type' => 'reporting_manager', 'sla_hours' => 24, 'on_breach' => 'remind'],
                ['name' => 'HR', 'approver_type' => 'role', 'approver' => 'hr_manager', 'sla_hours' => 48, 'on_breach' => 'escalate'],
            ],
        ],
        'hrms.attendance.regularisation' => [
            'label' => 'Attendance regularisation',
            'description' => 'Sign-off before a corrected punch is accepted.',
            'subject' => 'Regularisation request',
            'suggested_steps' => [
                ['name' => 'Reporting manager', 'approver_type' => 'reporting_manager', 'sla_hours' => 24, 'on_breach' => 'remind'],
            ],
            // ROUND 4. The first of six points wired onto the generic
            // ApprovalEngine. A chain here narrows who may decide a request —
            // it never widens it: the tenant's existing approve_leave
            // permission and scope still gate every decision underneath it.
            'enforced_by' => \App\Services\Attendance\AttendanceRegularisationApprovalWorkflow::class,
            'enforced_note' => 'Enforced when a request is submitted. Editing or deleting a chain '
                . 'does not change requests already in flight — they keep the ladder they '
                . 'were submitted under.',
        ],
        'talent.recruitment.requisition' => [
            'label' => 'Job requisition',
            'description' => 'Sign-off before a role is opened for hiring.',
            'subject' => 'Job requisition',
            'suggested_steps' => [
                ['name' => 'Department head', 'approver_type' => 'role', 'approver' => 'department_head', 'sla_hours' => 48, 'on_breach' => 'remind'],
                ['name' => 'HR', 'approver_type' => 'role', 'approver' => 'hr_manager', 'sla_hours' => 48, 'on_breach' => 'escalate'],
            ],
            // ROUND 5. talent_job_postings had nothing a chain could attach
            // to before this — a flat active/inactive toggle, no requester,
            // no pending state. A chain here now holds the posting at
            // 'Requested' (a new enum member — see the paired migration's
            // docblock for why 'Draft' was not reused) until approved
            // through POST job-postings/{id}/decision.
            'enforced_by' => \App\Services\Talent\RequisitionApprovalWorkflow::class,
            'enforced_note' => 'Enforced when a posting is created. Editing or deleting a chain does '
                . 'not change postings already awaiting a decision — they keep the ladder they were '
                . 'created under.',
        ],
        'talent.recruitment.offer' => [
            'label' => 'Offer approval',
            'description' => 'Sign-off before an offer is sent to a candidate.',
            'subject' => 'Offer',
            'suggested_steps' => [
                ['name' => 'HR', 'approver_type' => 'role', 'approver' => 'hr_manager', 'sla_hours' => 24, 'on_breach' => 'remind'],
            ],
            // ROUND 4. TalentOfferController::store() used to create AND
            // email an offer in one action with no internal sign-off at all.
            // A chain here now holds the send — the offer is still created
            // (as 'draft'), and the actual PDF/link/email work moves to
            // POST talent-offers/{id}/decision once the chain approves.
            'enforced_by' => \App\Services\Talent\OfferApprovalWorkflow::class,
            'enforced_note' => 'Enforced when an offer is created. Editing or deleting a chain does '
                . 'not change offers already awaiting a decision — they keep the ladder they were '
                . 'created under.',
        ],
        'talent.offboarding.clearance' => [
            'label' => 'Exit clearance',
            'description' => 'Sign-off before an exit case is closed.',
            'subject' => 'Exit case',
            'suggested_steps' => [
                ['name' => 'Reporting manager', 'approver_type' => 'reporting_manager', 'sla_hours' => 72, 'on_breach' => 'remind'],
                ['name' => 'HR', 'approver_type' => 'role', 'approver' => 'hr_manager', 'sla_hours' => 72, 'on_breach' => 'escalate'],
            ],
            // ROUND 4. updateStatus() lets a case move to ANY status freely,
            // with no sequencing or permission check — this gates only the
            // transition INTO 'Closed', matching this point's own subject
            // ("Exit case") and description. No role/manager check existed on
            // that transition before this.
            'enforced_by' => \App\Services\Talent\OffboardingClearanceApprovalWorkflow::class,
            'enforced_note' => 'Enforced when closing a case is requested. Editing or deleting a '
                . 'chain does not change a closure already awaiting a decision — it keeps the '
                . 'ladder it was submitted under.',
        ],
        'talent.mobility.transfer' => [
            'label' => 'Internal transfer',
            'description' => 'Sign-off before an employee moves team.',
            'subject' => 'Transfer request',
            'suggested_steps' => [
                ['name' => 'Current manager', 'approver_type' => 'reporting_manager', 'sla_hours' => 48, 'on_breach' => 'remind'],
                ['name' => 'HR', 'approver_type' => 'role', 'approver' => 'hr_manager', 'sla_hours' => 48, 'on_breach' => 'none'],
            ],
            // ROUND 4. Paired with a real fix, not just enforcement: store()
            // used to accept `status` directly from the request, so a caller
            // could create an already-'Completed' transfer with zero review,
            // immediately rewriting the employee's real department and job
            // role. Every transfer is created 'Pending' now regardless of
            // whether this tenant has a chain configured. The chain gates
            // only the transition into 'Completed' — the one that actually
            // moves the employee — matching this point's own description.
            'enforced_by' => \App\Services\Talent\MobilityTransferApprovalWorkflow::class,
            'enforced_note' => 'Enforced when completing a transfer is requested. Editing or deleting '
                . 'a chain does not change a completion already awaiting a decision — it keeps the '
                . 'ladder it was submitted under.',
        ],
        'competency.assessment.review' => [
            'label' => 'Capability mapping review',
            'description' => 'Sign-off before a capability mapping change takes effect.',
            'subject' => 'Mapping change',
            'suggested_steps' => [
                ['name' => 'Department head', 'approver_type' => 'role', 'approver' => 'department_head', 'sla_hours' => 72, 'on_breach' => 'remind'],
            ],
            // ROUND 4. This subject is s_competency_mapping_reviews
            // (MappingReviewController) — the registry's own "Mapping change"
            // label — not the separate competency/framework queue
            // Api\Competency\ApprovalController manages, confirmed by reading
            // both controllers directly. No role/manager check existed on
            // this endpoint before this, so a chain here is its first real
            // gate, not a narrowing of one.
            'enforced_by' => \App\Services\Competency\MappingReviewApprovalWorkflow::class,
            'enforced_note' => 'Enforced when a mapping change is submitted. Editing or deleting a '
                . 'chain does not change reviews already in flight — they keep the ladder they '
                . 'were submitted under.',
        ],
        'task.execution.approval' => [
            'label' => 'Task execution approval',
            'description' => 'Sign-off before submitted task evidence is accepted.',
            'subject' => 'Task submission',
            'suggested_steps' => [
                ['name' => 'Reporting manager', 'approver_type' => 'reporting_manager', 'sla_hours' => 48, 'on_breach' => 'remind'],
            ],
            // ROUND 4. Unlike the other enforced points, this endpoint had NO
            // role/manager check at all before this — any tenant member could
            // approve or reject any completed task. A chain here is this
            // point's first real gate, not a narrowing of one.
            'enforced_by' => \App\Services\TaskManagement\TaskExecutionApprovalWorkflow::class,
            'enforced_note' => 'Enforced when a task is marked completed. Editing or deleting a chain '
                . 'does not change tasks already awaiting a decision — they keep the ladder they '
                . 'were submitted under.',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Approver types
    |--------------------------------------------------------------------------
    |
    | `needs_value` is the distinction that matters: `role` and `user` are named by the
    | person configuring the chain, so they carry a value. The rest are DERIVED from the
    | record being approved at the moment it is approved — the requester's own reporting
    | manager, not a manager chosen now — so a value on them would be ignored, and the
    | validator blanks it rather than storing something the engine will never read.
    |
    */
    'approver_types' => [
        'reporting_manager' => [
            'label' => "The requester's reporting manager",
            'description' => 'Resolved from the record when the approval is raised.',
            'needs_value' => false,
        ],
        'department_head' => [
            'label' => "The requester's department head",
            'description' => 'Resolved from the record when the approval is raised.',
            'needs_value' => false,
        ],
        'role' => [
            'label' => 'Anybody with a role',
            'description' => 'Names a role key, such as hr_manager.',
            'needs_value' => true,
        ],
        'user' => [
            'label' => 'A named person',
            'description' => 'Names one user id. Consider a role instead — a named person leaves when they leave.',
            'needs_value' => true,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Escalation actions
    |--------------------------------------------------------------------------
    |
    | What happens when a step's SLA passes. `auto_approve` is offered because some
    | approvals are genuinely a formality and a stalled one blocks a person's leave —
    | but it is the one entry here that can approve something nobody looked at, so the
    | screen should say as much rather than list it as a neutral option.
    |
    */
    'escalation_actions' => [
        'none' => ['label' => 'Nothing', 'description' => 'The step simply waits.'],
        'remind' => ['label' => 'Remind the approver', 'description' => 'Notify them again.'],
        'escalate' => ['label' => 'Escalate', 'description' => 'Notify the next step up.'],
        'auto_approve' => ['label' => 'Approve automatically', 'description' => 'Approves without anybody reading it.'],
        'auto_reject' => ['label' => 'Reject automatically', 'description' => 'Rejects without anybody reading it.'],
    ],

    /*
    |--------------------------------------------------------------------------
    | Automatic decisions
    |--------------------------------------------------------------------------
    |
    | The one switch behind `auto_approve` / `auto_reject` above. OFF, and nothing in this
    | repository turns it on: a step whose SLA passes then waits (or escalates) instead of
    | deciding for somebody (`ApprovalEngine::autoDecisionsEnabled()`), and saving a chain
    | that asks for an automatic decision is refused in a sentence
    | (`WorkflowController::deadOptionProblem()`). It used to be read here without being
    | defined anywhere, so the answer was "off" by accident; it is now defined, so an
    | operator can read it and, deliberately, switch it on in the environment file.
    |
    */
    'auto_decisions_enabled' => (bool) env('G2G_PLATFORM_AUTO_DECIDE', false),

    /*
    |--------------------------------------------------------------------------
    | Scheduled tasks
    |--------------------------------------------------------------------------
    |
    | EVERY KEY IS BOUND TO A REAL ARTISAN COMMAND. LMS K-12's equivalent list
    | carries a label, a description and a cron expression and NO command, handler
    | or job of any kind — so even if somebody wrote the dispatcher its own
    | migration promises, there would be nothing for it to dispatch. A task key
    | that names no executable is a row, not a task.
    |
    | `tenant_scoped` IS THE FIELD THAT KEEPS THIS SCREEN HONEST.
    |
    | Only two of these six commands accept a tenant. `events:project` drains
    | EVERY organisation's events in one pass; there is no way to run it on a
    | different schedule for one of them. Offering a per-tenant override on a task
    | that cannot honour one would be a control that silently does nothing — which
    | is the whole class of defect this work exists to remove.
    |
    | So a tenant may override the two that are genuinely per-tenant, and the
    | screen shows the other four as installation-wide with the reason.
    |
    | `command` is the signature's name, which is also the key the run ledger
    | (`g2g_platform_task_runs`) records, so the three agree without translation.
    |
    */
    'tasks' => [
        'leave.escalate' => [
            'label' => 'Escalate overdue leave approvals',
            'description' => 'Widens who may decide a leave step that has waited too long, and '
                . 'applies any per-step SLA rule configured on the workflow console.',
            'command' => 'leave:escalate',
            'module' => 'hrms',
            'component' => 'hrms.leave',
            // Takes --tenant. Escalation thresholds are already per-tenant, so a
            // per-tenant schedule is meaningful here.
            'tenant_scoped' => true,
        ],
        'readiness.recompute' => [
            'label' => 'Recompute readiness gates',
            'description' => 'Advances the sustained-period counters behind each readiness gate.',
            'command' => 'readiness:recompute',
            'module' => 'organization',
            'component' => 'organization.departments',
            // Takes --tenant.
            'tenant_scoped' => true,
        ],
        'events.project' => [
            'label' => 'Drain the event store into its projections',
            'description' => 'Delivers recorded events to the audit log, capability evidence and '
                . 'task status history.',
            'command' => 'events:project',
            'module' => 'events',
            'component' => 'events.store',
            // NO --tenant option: one pass covers the whole installation, so it
            // cannot run on a different schedule for one organisation.
            'tenant_scoped' => false,
            'estate_reason' => 'One pass drains every organisation together.',
        ],
        'events.react' => [
            'label' => 'Run event reactors',
            'description' => 'Issues certificates, assigns learning and sends notifications in '
                . 'response to recorded events.',
            'command' => 'events:react',
            'module' => 'events',
            'component' => 'events.store',
            'tenant_scoped' => false,
            'estate_reason' => 'One pass covers every organisation together.',
        ],
        'certifications.scan_expiry' => [
            'label' => 'Scan for expiring certifications',
            'description' => 'Emits certification.expiring as a renewal window is crossed, and certification.expired once a valid-until date has passed (default: the last 30 days).',
            'command' => 'certifications:scan-expiry',
            'module' => 'competency',
            'component' => 'competency.certification',
            'tenant_scoped' => false,
            'estate_reason' => 'Sweeps a whole database connection rather than one organisation.',
        ],
        'competency.scan_overdue_plans' => [
            'label' => 'Scan for overdue development plans',
            'description' => 'Emits development_plan.overdue once per plan and due date (default: plans that fell due in the last 30 days).',
            'command' => 'competency:scan-overdue-plans',
            'module' => 'competency',
            'component' => 'competency.assessment',
            'tenant_scoped' => false,
            'estate_reason' => 'Sweeps a whole database connection rather than one organisation.',
        ],
        /*
         * ROUND 4. The escalation sweep for every workflow point ApprovalEngine
         * enforces — see config/platform_services.php's own `workflows` array
         * for which of the eight declared points actually carry an
         * `enforced_by` key. Tagged 'events' rather than one business module:
         * it sweeps attendance, talent (three points) and competency together
         * in one pass, so no single module honestly owns it — the same reason
         * events:project/events:react are tagged 'events' rather than one of
         * the modules whose events they happen to process.
         */
        'approvals.escalate' => [
            'label' => 'Escalate overdue approvals',
            'description' => 'Widens who may decide a step that has waited too long, for every '
                . 'platform-enforced workflow point (attendance regularisation, offers, offboarding '
                . 'clearance, mobility transfers, competency reviews, task execution approval).',
            'command' => 'approvals:escalate',
            'module' => 'events',
            'component' => 'events.store',
            // One sweep across every tenant and every enforced point together,
            // the same reason events:project has no --tenant option.
            'tenant_scoped' => false,
            'estate_reason' => 'One pass sweeps every organisation and every enforced point together.',
        ],

        /*
         * S1 / SCH (7 Dec 2026): until now only 7 of the 22 scheduled jobs were described here, so the Scheduler screen showed the others as "not declared". These four are the jobs
         * that can message people or delete for good, which are the ones somebody needs to be able to read about before the clock is switched on. All four are estate-wide: one pass
         * covers every organisation, so none can be given a per-organisation schedule.
         */
        'gtm.tick' => [
            'label' => 'Sales and marketing timed pass',
            'description' => 'Every 5 minutes: recovers stuck sends, records the weekly quiet-opportunity, overdue-opportunity and overdue-invoice events, and writes the daily snapshots. '
                . 'Outreach sending stays off unless GTM_OUTREACH_SCHEDULER_ENABLED and GTM_OUTREACH_SENDING_ENABLED are set. The events it records are delivered by events:react: '
                . 'in-app only while NOTIFY_EMAIL_MODE is off.',
            'command' => 'gtm:tick',
            'module' => 'events',
            'component' => 'events.store',
            'tenant_scoped' => false,
            'estate_reason' => 'One pass covers every organisation together.',
        ],
        'automations.tick' => [
            'label' => 'Workflow clock',
            'description' => 'Every minute: starts the scheduled workflows whose time has come, reacts to the events workflows listen for, runs what is waiting and records that the clock is alive. '
                . 'It sends nothing outside the product: a workflow can only tell people in the app and give them tasks.',
            'command' => 'automations:tick',
            'module' => 'organization',
            'component' => 'organization.departments',
            'tenant_scoped' => false,
            'estate_reason' => 'One pass covers every organisation together; each workflow still runs inside its own organisation.',
        ],
        'communications.dispatch' => [
            'label' => 'Message delivery clock',
            'description' => 'Every minute: sends the Communication messages whose time has come (after quiet hours, or a retry after a temporary error), marks the ones nobody will finish, and records that the clock is alive. '
                . 'It sends only messages the Communication system itself wrote as waiting; an organisation in watch-only mode never has any.',
            'command' => 'communications:dispatch',
            'module' => 'events',
            'component' => 'events.store',
            'tenant_scoped' => false,
            'estate_reason' => 'One pass covers every organisation together; each message still goes out through its own organisation\'s account.',
        ],
        'reports.send_scheduled' => [
            'label' => 'Send scheduled reports',
            'description' => 'Every 15 minutes: queues the e-mailed report runs whose time has come. It sends e-mail, behind the organisation switch, and the mail leaves only while a queue worker runs.',
            'command' => 'reports:send-scheduled',
            'module' => 'events',
            'component' => 'events.store',
            'tenant_scoped' => false,
            'estate_reason' => 'One pass covers every organisation together.',
        ],
        'social.publish_due' => [
            'label' => 'Publish scheduled social posts',
            'description' => 'Every minute: publishes the Facebook and Instagram posts a person approved and scheduled, when their time comes.',
            'command' => 'social:publish-due',
            'module' => 'events',
            'component' => 'events.store',
            'tenant_scoped' => false,
            'estate_reason' => 'One pass covers every organisation together.',
        ],
        'social.agent_tick' => [
            'label' => 'Social agent clock',
            'description' => 'Every minute: starts a social agent picture that never started, ends a run that never finished, and prepares the post of each daily agent whose time is near (once per day). An agent set to review only prepares the post for a person to approve; an agent an administrator set to publish on its own also schedules it (the post then goes out through the publish clock).',
            'command' => 'social:agent-tick',
            'module' => 'events',
            'component' => 'events.store',
            'tenant_scoped' => false,
            'estate_reason' => 'One pass covers every organisation together; each agent still works inside its own organisation.',
        ],
        'calendar.fire_reminders' => [
            'label' => 'Fire calendar reminders',
            'description' => 'Every 5 minutes: turns a calendar reminder whose time has come into an in-app notice. It sends no e-mail.',
            'command' => 'calendar:fire-reminders',
            'module' => 'events',
            'component' => 'events.store',
            'tenant_scoped' => false,
            'estate_reason' => 'One pass covers every organisation together.',
        ],
        'competency.course_autopilot' => [
            'label' => 'Course autopilot (competencies, skills)',
            'description' => 'Every 5 minutes: for each organisation whose administrator switched an autopilot on, prepares ONE DRAFT course at a time for the records nobody has a course for - every competency (as before), or only the skills a requirement asked for. It never publishes. It does nothing for an organisation or a module that has not been switched on.',
            'command' => 'ai:competency-course-autopilot',
            'module' => 'events',
            'component' => 'events.store',
            'tenant_scoped' => false,
            'estate_reason' => 'One pass covers every organisation that switched it on; each course is created inside its own organisation.',
        ],
        'talent.interview_sweep' => [
            'label' => 'Interview scorecard reminders',
            'description' => 'Every 15 minutes: reminds the interviewers who still owe a scorecard (the first reminder 60 minutes after the interview ended, then every 24 hours, at most 7, only between 08:00 and 20:00 on the organisation\'s own clock) '
                . 'and clears an outside interviewer\'s old access 30 days after it ended. A person with an account gets an in-app notice (delivered by events:react); a guest gets an e-mail, only while e-mail is on for the organisation. It never settles an interview.',
            'command' => 'talent:interview-sweep',
            'module' => 'events',
            'component' => 'events.store',
            'tenant_scoped' => false,
            'estate_reason' => 'One pass covers every organisation together; each reminder is judged on its own organisation\'s clock.',
        ],
        'exit.apply_access_doors' => [
            'label' => 'Close the access of people who have left',
            'description' => 'Every 15 minutes: for every exit case whose last working day has passed, closes the person\'s work access (they keep only their own payslips and documents) and, when the days chosen in '
                . 'Master Setup > Leaving the company are over, switches their login off and ends their sign-ins. Nothing is deleted. It leaves alone the last administrator of an organisation, a person who joined after '
                . 'the exit, and a leaving date HR changed by hand, and it is safe to run twice. HELD by default (see scheduler_hold below): a server with exit cases from months ago would close all of them in its first run. '
                . '`php artisan exit:apply-access-doors --dry-run` prints exactly what it would do.',
            'command' => 'exit:apply-access-doors',
            'module' => 'talent',
            'component' => 'talent.offboarding',
            'tenant_scoped' => false,
            'estate_reason' => 'One pass covers every organisation together; each person is judged on their own organisation\'s day and grace window.',
        ],
        'talent.assessment_sweep' => [
            'label' => 'Close timed tests nobody handed in',
            'description' => 'Every 15 minutes: a timed candidate test that was started, ran out of time more than 5 minutes ago and was never handed in is handed in and decided exactly as the candidate\'s own Submit would be '
                . '(the answers saved before the time ran out count; an answer that needs a person still waits for one; nobody is rejected). It never touches a test that was only sent, a test with no time limit, or a test that was already running before the server timer existed. '
                . 'It sends no e-mail and no notice.',
            'command' => 'talent:assessment-sweep',
            'module' => 'events',
            'component' => 'events.store',
            'tenant_scoped' => false,
            'estate_reason' => 'One pass covers every organisation together; each test is closed inside its own organisation.',
        ],

        'task.role_mapping' => [
            'label' => 'Task agents (job role mapping, completed task check, daily runs)',
            'description' => 'Every 5 minutes, only for organisations whose administrator switched an agent on: links new tasks to job role tasks; approves or sends back tasks completed since then, as that administrator; runs each daily requirement once a day (read only). It does nothing for other organisations.',
            'command' => 'ai:task-role-mapping',
            'module' => 'events',
            'component' => 'events.store',
            'tenant_scoped' => false,
            'estate_reason' => 'One pass covers every organisation that switched it on; each task is linked inside its own organisation.',
        ],

        'documents.purge_trash' => [
            'label' => 'Purge document trash',
            'description' => 'Daily: permanently deletes document-library rows and files that have been in the trash for longer than the retention period. HELD by default (see scheduler_hold below): '
                . 'it deletes for good and the first run would act on the whole backlog at once.',
            'command' => 'documents:purge-trash',
            'module' => 'events',
            'component' => 'events.store',
            'tenant_scoped' => false,
            'estate_reason' => 'One pass covers the whole database of this server.',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Held scheduled tasks
    |--------------------------------------------------------------------------
    |
    | A task key listed here stays in the schedule but does not start: its schedule line carries a `->skip(...)` that asks `App\Services\Platform\SchedulerGuards::isHeld()`, the run ledger
    | records one "held" row instead of a run, and the Scheduler screen's description of the task says it is held and why. Nothing is deleted from the schedule, so releasing a task is one
    | change of one setting, with no deploy.
    |
    | WHY THESE TWO, AND WHY BY DEFAULT. A first clock start on a server where the scheduler has never run points every job at months of backlog. Most backlogs are harmless; these two
    | are not, and neither can be undone:
    |   leave.escalate         widens who may decide a leave step and writes `escalated_at` once. 37 steps of one organisation have waited since 7 Sep and would all be escalated at once.
    |   documents.purge_trash  permanently deletes trashed documents (rows and files). 48 are due on the live database.
    |
    | THE OWNER RELEASES A TASK BY CHANGING THE ENV LINE: `SCHEDULER_HOLD=documents.purge_trash` releases leave.escalate and keeps the other held; `SCHEDULER_HOLD=none` (or an empty value)
    | releases both. When the line is absent altogether the DEFAULT below applies, i.e. both are held. After editing the env file, clear the config cache (`php artisan config:clear`).
    | Read `php artisan scheduler:preflight` first: it prints what each held task would act on.
    |
    | Only keys of `tasks` above can be listed. Everything else is never held by default.
    |
    */
    'scheduler_hold' => $schedulerHold,

    /*
    |--------------------------------------------------------------------------
    | Fields Configuration — the tables a custom field may be added to
    |--------------------------------------------------------------------------
    |
    | AN ALLOWLIST, AND THE REASON IS A DEFECT IN THE PRODUCT THIS WAS PORTED FROM.
    |
    | LMS K-12's `CustomFieldApiController::ensureColumnExists()` runs
    | `ALTER TABLE <table_name> ADD COLUMN ...` where `table_name` is validated only as
    | `required|string|max:50`. There is no allowlist, so any authorised caller can add a
    | column to ANY table in the schema — including the ones holding credentials and
    | rights — and the column is global while the field row is tenant-scoped.
    |
    | This is that list. A table not named here cannot receive a custom field, whatever
    | the request says.
    |
    | `module` is Round 3's addition, for the decentralized Fields Configuration tab
    | each module's own navigation now carries — it is the honest reading of who owns
    | the record, not an arbitrary tag: an employee record belongs to Organisation's
    | own master data, a leave request to HRMS. A table with no owning module would
    | show under none of the decentralized tabs and only the central one.
    |
    */
    'custom_field_tables' => [
        'tbluser' => ['label' => 'Employee record', 'module' => 'organization'],
        // Round 2. The obvious second entry: hrms.leave.approval is the one
        // enforced workflow point, and LeaveRequestDetailsDrawer is a real,
        // already-shipped review surface to render these on — added together with
        // this row, in the same change, so the allowlist entry is never a promise
        // with no form behind it. See CustomFieldValueController::recordBelongsToTenant()
        // for the matching tenant-ownership check this table needed.
        'hrms_emp_leaves' => ['label' => 'Leave request', 'module' => 'hrms'],
        'hrms_leave_types' => ['label' => 'Leave type', 'module' => 'hrms'],
        'hrms_holidays' => ['label' => 'Holiday', 'module' => 'hrms'],
        'hrms_expense_categories' => ['label' => 'Expense category', 'module' => 'hrms'],
        'lms_virtual_classroom' => ['label' => 'Training session', 'module' => 'lms'],
        'g2g_integration_credentials' => ['label' => 'Integration credential', 'module' => 'organization'],
        'org_locations' => ['label' => 'Center', 'module' => 'organization'],
        'org_details' => ['label' => 'Organization profile', 'module' => 'organization'],
        'hrms_shifts' => ['label' => 'Shift', 'module' => 'organization'],
        'hrms_departments' => ['label' => 'Department', 'module' => 'organization'],
        'department_policies' => ['label' => 'Department policy', 'module' => 'organization'],
        'department_rules' => ['label' => 'Department rule', 'module' => 'organization'],
        'department_sops' => ['label' => 'Department SOP', 'module' => 'organization'],
        'document_folders' => ['label' => 'Document folder', 'module' => 'organization'],
        's_competency_career_paths' => ['label' => 'Competency career path', 'module' => 'competency'],
        's_competency_certification_requirements' => ['label' => 'Certification requirement', 'module' => 'competency'],
        'gtm_workflows' => ['label' => 'Workflow', 'module' => 'crm'],
        'gtm_outreach_messages' => ['label' => 'Outreach message', 'module' => 'crm'],
        'gtm_segments' => ['label' => 'Segment', 'module' => 'crm'],
        'gtm_campaigns' => ['label' => 'Campaign', 'module' => 'crm'],
        's_competency_frameworks' => ['label' => 'Competency framework', 'module' => 'competency'],
        's_competency_assessment_cycles' => ['label' => 'Review cycle', 'module' => 'competency'],
        's_performance_goals' => ['label' => 'Performance goal', 'module' => 'talent'],
        's_performance_appraisals' => ['label' => 'Performance appraisal', 'module' => 'talent'],
        // CRM Marketing migration. The system fields confirmed from the
        // legacy CRM (Lead Status, Account Type, Campaign Status, etc.) are
        // real columns on these tables, not custom fields - this entry only
        // governs admin-ADDED fields on top of that fixed set.
        'crm_leads' => ['label' => 'Lead', 'module' => 'crm'],
        'crm_contacts' => ['label' => 'Contact', 'module' => 'crm'],
        'crm_organizations' => ['label' => 'Organization', 'module' => 'crm'],
        'crm_campaigns' => ['label' => 'Campaign', 'module' => 'crm'],
        // CRM Sales migration. Same reasoning as Marketing above - these
        // govern admin-ADDED fields only, on top of the fixed real-column set.
        'crm_opportunities' => ['label' => 'Opportunity', 'module' => 'crm'],
        'crm_quotes' => ['label' => 'Quote', 'module' => 'crm'],
        'crm_products' => ['label' => 'Product / Service', 'module' => 'crm'],
        // CRM order-to-cash migration. Same reasoning as Sales/Marketing
        // above - admin-ADDED fields only, on top of each table's fixed
        // real-column set.
        'crm_sales_orders' => ['label' => 'Sales Order', 'module' => 'crm'],
        'crm_invoices' => ['label' => 'Invoice', 'module' => 'crm'],
        // CRM Support migration. Same reasoning as every prior CRM phase -
        // admin-ADDED fields only, on top of each table's fixed real-column set.
        'crm_tickets' => ['label' => 'Ticket', 'module' => 'crm'],
        'crm_faqs' => ['label' => 'FAQ', 'module' => 'crm'],
        'crm_service_contracts' => ['label' => 'Service Contract', 'module' => 'crm'],
        'crm_assets' => ['label' => 'Asset', 'module' => 'crm'],
        'crm_email_templates' => ['label' => 'Email Template', 'module' => 'crm'],
        'task_management_backlog_items' => ['label' => 'Backlog item', 'module' => 'task'],
        'talent_team_members' => ['label' => 'Hiring team member', 'module' => 'talent'],
        // Finish run, 24 Dec 2026 (D15): the Schedule interview / Reschedule interview drawer (config/fields.php says the same, and FieldRegistryTest fails when the two lists differ).
        'talent_interview_schedules' => ['label' => 'Interview schedule', 'module' => 'talent'],
    ],

    /*
    |--------------------------------------------------------------------------
    | Integrations — every third-party connection this platform declares
    |--------------------------------------------------------------------------
    |
    | NOTE (21 Dec 2026): the Integrations page and its API (`/api/platform/integrations`, IntegrationController) were removed by owner decision, and so was the
    | `webhook` provider that stood in this list (nothing in the product sent to it). This list is now read by one place only: Communication's accounts (`AccountDirectory::otherConnections`
    | names the entries that are not mail, SMS, WhatsApp or push, as one read-only line). The vault table `g2g_integration_credentials` and the SMTP/SMS/WhatsApp
    | testers stay: Communication > Accounts saves and tests through them.
    |
    | Round 2. Before this, "Integration" was four unrelated surfaces: a read-only env
    | check on the task-management session endpoint (Gemini/n8n/FCM), an honest 501 stub
    | for Google OAuth (NangoController), a real tokenless CRUD scoped to LMS
    | (lms_integrations via LmsPartnerController), and nothing at all for anything else.
    | This is the one registry naming all of them, plus the two genuinely new providers
    | this round adds.
    |
    | `kind` described how the removed IntegrationController presented and handled a provider; it still tells a reader what each entry is:
    |
    |   readonly_env    a flag read from config()/env(), same as SessionController's
    |                    existing check — status only, nothing to save or test here.
    |   oauth_stub       NangoController's honest "not configured" — shown, not hidden.
    |   crud_existing    a real, working screen elsewhere (LMS Administration &
    |                    Governance) — summarised and linked to, never re-implemented.
    |   credential       NEW. Backed by g2g_integration_credentials, an encrypted vault
    |                    that did not exist before this round. `fields` describes the
    |                    form; a `type: password` field is never echoed back once saved.
    |
    | SMTP was chosen as a `credential` provider deliberately: it is "bring your own
    | endpoint" — genuinely testable with a real handshake — without requiring a
    | Razorpay/WhatsApp-style vendor account this environment does not have. See
    | SmtpIntegrationTester.
    */
    'integrations' => [
        'gemini' => [
            'label' => 'Gemini AI task generation',
            'description' => 'Drafts task titles and descriptions in the create-task form.',
            'module' => 'task',
            'kind' => 'readonly_env',
            'env' => 'GEMINI_API_KEY',
        ],
        'n8n' => [
            'label' => 'n8n task webhook',
            'description' => 'Notifies an n8n workflow whenever a task is created through the API.',
            'module' => 'task',
            'kind' => 'readonly_env',
            'env' => 'N8N_TASK_WEBHOOK_URL',
        ],
        'fcm' => [
            'label' => 'Push notifications (FCM)',
            'description' => 'Delivers task notifications to mobile devices.',
            'module' => 'task',
            'kind' => 'readonly_env',
            'env' => 'FCM_SERVER_KEY',
        ],
        'google_calendar' => [
            'label' => 'Google Calendar (OAuth)',
            'description' => 'Syncs calendar events via Nango-brokered OAuth. Not configured on this '
                . 'installation — NangoController fails honestly rather than erroring.',
            'module' => 'lms',
            'kind' => 'oauth_stub',
        ],
        'lms_partners' => [
            'label' => 'LMS trainers, vendors & integrations',
            'description' => 'Third-party providers connected from LMS Administration & Governance. '
                . 'Tokenless by design — access tokens stay with the provider.',
            'module' => 'lms',
            'kind' => 'crud_existing',
            'screen' => '/module/lms/administration/administration-and-governance',
        ],
        'smtp' => [
            'label' => 'SMTP email',
            'description' => 'An outbound mail server this organisation controls.',
            'module' => 'events',
            'kind' => 'credential',
            'fields' => [
                ['key' => 'host', 'label' => 'Host', 'type' => 'text', 'required' => true],
                ['key' => 'port', 'label' => 'Port', 'type' => 'number', 'required' => true],
                ['key' => 'encryption', 'label' => 'Encryption', 'type' => 'select', 'required' => true, 'options' => ['none', 'tls', 'ssl']],
                ['key' => 'username', 'label' => 'Username', 'type' => 'text', 'required' => false],
                ['key' => 'password', 'label' => 'Password', 'type' => 'password', 'required' => false],
                ['key' => 'from_address', 'label' => 'From address', 'type' => 'text', 'required' => true],
            ],
        ],
        // CRM Sales migration. hp_erp already has a real, working SMS gateway
        // mechanism (`sms_api_details` / authController::sendSMS()) — a
        // generic, per-tenant, URL-template HTTP gateway, used today only for
        // login OTP, with no admin screen to configure it. Rather than build
        // a bespoke CRM-specific admin screen, this one registry entry gives
        // it the same encrypted-vault treatment SMTP has.
        // Fields mirror `sms_api_details`'s real columns exactly. The CRM
        // "Send SMS" action reads from this vault first, falling back to the
        // legacy `sms_api_details` row if a tenant has not re-saved here yet
        // — see SmsIntegrationTester and the CRM SMS adapter.
        //
        // A real "Test Connection" here would send an actual priced text,
        // unlike SMTP's free connectivity check — SmsIntegrationTester
        // does a reachability-only check and never sends to a live number.
        'sms' => [
            'label' => 'SMS gateway',
            'description' => 'A per-tenant SMS provider used for CRM notifications.',
            'module' => 'crm',
            'kind' => 'credential',
            'fields' => [
                ['key' => 'url', 'label' => 'Gateway URL', 'type' => 'text', 'required' => true],
                ['key' => 'pram', 'label' => 'Query prefix', 'type' => 'text', 'required' => false],
                ['key' => 'mobile_var', 'label' => 'Mobile number parameter', 'type' => 'text', 'required' => true],
                ['key' => 'text_var', 'label' => 'Message parameter', 'type' => 'text', 'required' => true],
                ['key' => 'last_var', 'label' => 'Trailing query string', 'type' => 'text', 'required' => false],
                // Optional, and deliberately separate from the other fields: filling
                // this in is what turns "Test Connection" from a safe reachability
                // check into an actual SMS send. Left blank, no real text ever goes out.
                ['key' => 'test_mobile_number', 'label' => 'Test mobile number (optional — sends a real test SMS)', 'type' => 'text', 'required' => false],
            ],
        ],
        // The organisation's own WhatsApp Business (Cloud API) account - the same mechanism LMS K12
        // uses (Meta Graph API + approved templates `parents_` / `p2` / `p3`). Credentials are
        // per organisation and encrypted in the vault; "Test Connection" only reads the number's
        // profile from Meta and never sends a message.
        'whatsapp' => [
            'label' => 'WhatsApp Business (Cloud API)',
            'description' => 'Sends WhatsApp messages from this organisation\'s own WhatsApp Business number using approved templates.',
            'module' => 'crm',
            'kind' => 'credential',
            'fields' => [
                ['key' => 'user_whatsapp_no', 'label' => 'WhatsApp number', 'type' => 'text', 'required' => true],
                ['key' => 'access_token', 'label' => 'Permanent access token', 'type' => 'password', 'required' => true],
                ['key' => 'phone_number_id', 'label' => 'Phone number ID', 'type' => 'text', 'required' => true],
                ['key' => 'api_version', 'label' => 'Graph API version (default v25.0)', 'type' => 'text', 'required' => false],
                // Optional, and only needed to learn what happened AFTER Meta accepted a message (delivered / read /
                // failed). Callback URL to enter in the Meta app: <this backend>/api/whatsapp/webhook. Without them a
                // message still sends, and its status stays "sent" (accepted) - never "delivered".
                ['key' => 'webhook_verify_token', 'label' => 'Webhook verify token (you choose it; enter the same in the Meta app)', 'type' => 'password', 'required' => false],
                ['key' => 'app_secret', 'label' => 'Meta app secret (verifies delivery reports)', 'type' => 'password', 'required' => false],
            ],
        ],
    ],

];
