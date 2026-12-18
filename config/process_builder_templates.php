<?php

/*
|--------------------------------------------------------------------------
| Process builder: starter templates, as data
|--------------------------------------------------------------------------
|
| Docs/platform-services/process-builder/CONTRACT.md sections 1 and 5. `App\Domain\Process\Library\TemplateLibrary` merges this file with the generic per-category starters in
| config/department_processes.php (`templates`) and with the organisation's own processes that carry `is_template = 1`.
|
| WHAT THIS FILE REPLACES. The old Add process page carried 14 written procedures as a TypeScript constant (g2gv0/lib/platform/process-templates.ts), each a block of text in a
| tiny mini-language ("1. [approval] Do the thing (Role)") that a parser read back into steps. They are converted here, step for step, into STRUCTURED templates: every step has a
| type, a title, a suggested doer and a due time as data, so nothing has to be parsed and nothing can be silently dropped. The parity test (TemplateParityTest) reads the old file
| and checks that each converted template says the same thing the old parser read from it.
|
| THE RULES OF CONVERSION
|
|   - `Objective:` is the process's description, `Trigger:` is the title of its Start step, `Completion:` is the title of its End step.
|   - A trailing "(Role)" is kept as `actor` and becomes the step's `actor_hint`: a SUGGESTION shown beside the step, never an assignment. Turning prose into a person is a guess
|     with somebody's workload attached, so the step stays "nobody yet" until a person, a role or the department head is chosen.
|   - "[approval]" is an `approval` step. Anything else is a `task`. The one exception is the actor "Notification", which was never a person: that step is a `notification`.
|   - Due times follow what the old page suggested: 7 days for a task, 2 for an approval (`default_days`). A step says `days` only when it differs.
|   - Steps run one after another unless they say `branches` (a decision: label => the key of the step it leads to) or `next` (the key of the step that follows, `end` for the End).
|
| MODULES are written as the menu's own slug (the path after /module/), the same key a process stores in `module_key`; the old registry key is noted beside each, and
| `events` (the Event Bus) belongs to Organizational Management. GROUPS are the old page's groups under the same keys, plus two for CRM, which had none: they are SYSTEM groups
| like the ones in config/department_processes.php (`categories`), listed beside them, never editable by an organisation.
|
| Adding a template needs no migration and no deploy of the front end: add an entry here.
*/

return [

    /*
    | Groups beyond config('department_processes.categories'). `module` is the module the group is about (null: any); `heading` is the heading the group picker lists it under.
    */
    'groups' => [
        ['key' => 'hrms.onboarding_offboarding', 'label' => 'Onboarding and offboarding', 'heading' => 'People & HR', 'module' => 'hrit-solutions'],
        ['key' => 'hrms.leave_management', 'label' => 'Leave management', 'heading' => 'People & HR', 'module' => 'hrit-solutions'],
        ['key' => 'organization.department_lifecycle', 'label' => 'Department lifecycle', 'heading' => 'Governance & Internal Comms', 'module' => 'organizational-management'],
        ['key' => 'talent.recruitment', 'label' => 'Recruitment', 'heading' => 'People & HR', 'module' => 'talent-management'],
        ['key' => 'competency.capability_development', 'label' => 'Capability development', 'heading' => 'People & HR', 'module' => 'capability-intelligence'],
        ['key' => 'lms.course_management', 'label' => 'Course management', 'heading' => 'People & HR', 'module' => 'lms'],
        ['key' => 'task.project_management', 'label' => 'Project management', 'heading' => 'Operations & Delivery', 'module' => 'task-management'],
        ['key' => 'events.platform_operations', 'label' => 'Platform operations', 'heading' => 'Operations & Delivery', 'module' => 'organizational-management'],
        ['key' => 'crm.sales_follow_up', 'label' => 'Sales follow-up', 'heading' => 'Sales & Revenue', 'module' => 'crm'],
        ['key' => 'crm.customer_care', 'label' => 'Customer care', 'heading' => 'Customer & Support', 'module' => 'crm'],
    ],

    /*
    | What a step is due after, in days, when a template step does not say (what the old Add process page suggested: 7 for a task, 2 for an approval).
    */
    'default_days' => ['task' => 7, 'approval' => 2],

    /*
    | What a run may be ABOUT (`subject_type` of a run). An allowlist, not free text: the subject decides who `subject_manager` means and what a run is listed under.
    | key => the words the start dialog shows.
    */
    'subject_types' => [
        'employee' => 'A person in this organisation',
        'department' => 'A department',
        'candidate' => 'A candidate',
        'lead' => 'A lead',
        'account' => 'A customer organisation',
        'contact' => 'A contact',
        'ticket' => 'A support ticket',
        'course' => 'A course',
        'project' => 'A project',
        'task' => 'A task',
        'other' => 'Something else',
    ],

    'templates' => [

        // ─── the 14 procedures of the old Add process page ──────────────────────────────────────────────────────────────────────────────────────────

        'hrms.onboarding' => [   // old module: hrms
            'name' => 'New joiner onboarding',
            'module' => 'hrit-solutions',
            'group' => 'hrms.onboarding_offboarding',
            'objective' => 'Onboard a new joiner before their first day',
            'trigger' => 'An offer is accepted',
            'completion' => 'The joiner has a laptop, a desk and a signed contract',
            'steps' => [
                ['type' => 'task', 'title' => 'Raise the IT equipment request', 'actor' => 'IT'],
                ['type' => 'task', 'title' => 'Confirm the signed contract is filed', 'actor' => 'HR'],
                ['type' => 'approval', 'title' => 'Approve the seating allocation', 'actor' => 'Facilities Head'],
                ['type' => 'task', 'title' => 'Send the welcome email with the first-day schedule', 'actor' => 'HR'],
            ],
        ],

        'hrms.leave_exception' => [   // old module: hrms
            'name' => 'Leave taken during a blackout period',
            'module' => 'hrit-solutions',
            'group' => 'hrms.leave_management',
            'objective' => 'Handle a leave request that falls inside a declared blackout period',
            'trigger' => 'An employee submits leave that overlaps a blackout window',
            'completion' => 'The request carries a recorded decision and the employee has been told',
            'steps' => [
                ['type' => 'task', 'title' => 'Flag the request for manual review', 'actor' => 'HR'],
                ['type' => 'approval', 'title' => 'Approve or decline the exception', 'actor' => 'Department Head'],
                ['type' => 'task', 'title' => 'Record the reason against the request', 'actor' => 'HR'],
                ['type' => 'task', 'title' => 'Notify the employee of the outcome', 'actor' => 'HR'],
            ],
        ],

        'organization.department_close' => [   // old module: organization
            'name' => 'Closing a department',
            'module' => 'organizational-management',
            'group' => 'organization.department_lifecycle',
            'objective' => 'Wind down a department that no longer has any active headcount',
            'trigger' => 'The last employee in a department is transferred or offboarded',
            'completion' => 'The department is inactive and nothing active still points to it',
            'steps' => [
                ['type' => 'task', 'title' => 'Confirm no active employee still reports to the department', 'actor' => 'HR'],
                ['type' => 'task', 'title' => 'Reassign any open tasks owned by the department', 'actor' => 'Department Head'],
                ['type' => 'approval', 'title' => "Approve the department's closure", 'actor' => 'HR Manager'],
                ['type' => 'task', 'title' => 'Mark the department inactive', 'actor' => 'HR'],
            ],
        ],

        'organization.new_department' => [   // old module: organization
            'name' => 'Standing up a new department',
            'module' => 'organizational-management',
            'group' => 'organization.department_lifecycle',
            'objective' => 'Create a new department and get it ready to receive employees',
            'trigger' => 'Leadership approves a new department',
            'completion' => 'The department exists, has a head, and can receive transfers',
            'steps' => [
                ['type' => 'task', 'title' => 'Create the department record', 'actor' => 'HR'],
                ['type' => 'task', 'title' => 'Assign a department head', 'actor' => 'HR'],
                ['type' => 'approval', 'title' => "Approve the department's budget code", 'actor' => 'Finance'],
                ['type' => 'task', 'title' => 'Announce the new department', 'actor' => 'HR'],
            ],
        ],

        'talent.offer_withdrawal' => [   // old module: talent
            'name' => 'Withdrawing an accepted offer',
            'module' => 'talent-management',
            'group' => 'talent.recruitment',
            'objective' => 'Withdraw an offer that has already been accepted',
            'trigger' => 'A background check fails, or the role is cancelled before the start date',
            'completion' => 'The candidate has been told, and no onboarding work remains open for them',
            'steps' => [
                ['type' => 'approval', 'title' => 'Approve the withdrawal', 'actor' => 'Talent Lead'],
                ['type' => 'task', 'title' => 'Notify the candidate in writing', 'actor' => 'Recruiter'],
                ['type' => 'task', 'title' => 'Cancel any onboarding tasks already raised', 'actor' => 'HR'],
                ['type' => 'task', 'title' => 'Close the requisition or re-open it for the role', 'actor' => 'Recruiter'],
            ],
        ],

        'talent.new_requisition' => [   // old module: talent
            'name' => 'Opening a new job requisition',
            'module' => 'talent-management',
            'group' => 'talent.recruitment',
            'objective' => 'Get a new role approved and live on the careers page',
            'trigger' => 'A hiring manager requests a new headcount',
            'completion' => 'The role is live and accepting applications',
            'steps' => [
                ['type' => 'task', 'title' => 'Draft the job description', 'actor' => 'Hiring Manager'],
                ['type' => 'approval', 'title' => 'Approve the headcount and budget', 'actor' => 'Finance'],
                ['type' => 'approval', 'title' => 'Approve the final job posting', 'actor' => 'Talent Lead'],
                ['type' => 'task', 'title' => 'Publish the role to the careers page', 'actor' => 'Recruiter'],
            ],
        ],

        'competency.certification_renewal' => [   // old module: competency
            'name' => 'Certification renewal reminder',
            'module' => 'capability-intelligence',
            'group' => 'competency.capability_development',
            'objective' => 'Get a certification renewed before it lapses',
            'trigger' => 'A certification enters its renewal window',
            'completion' => 'The certification is renewed, or a lapse has been formally accepted',
            'steps' => [
                ['type' => 'notification', 'title' => 'Notify the certificate holder', 'actor' => 'Notification'],
                ['type' => 'task', 'title' => 'Confirm the renewal booking or exam date', 'actor' => 'Employee'],
                ['type' => 'approval', 'title' => 'Approve the renewal cost if one is required', 'actor' => 'Department Head'],
                ['type' => 'task', 'title' => 'Record the new certification once issued', 'actor' => 'HR'],
            ],
        ],

        'competency.gap_remediation' => [   // old module: competency
            'name' => 'Closing a capability gap',
            'module' => 'capability-intelligence',
            'group' => 'competency.capability_development',
            'objective' => 'Address a skill or knowledge gap flagged against an employee',
            'trigger' => 'A competency assessment or manager review raises a capability flag',
            'completion' => 'The flag is resolved, or a follow-up review date is recorded',
            'steps' => [
                ['type' => 'task', 'title' => "Confirm the gap with the employee's manager", 'actor' => 'Department Head'],
                ['type' => 'task', 'title' => 'Assign the relevant learning or coaching', 'actor' => 'HR'],
                ['type' => 'approval', 'title' => 'Approve the remediation plan', 'actor' => 'Department Head'],
                ['type' => 'task', 'title' => 'Re-assess once the plan is complete', 'actor' => 'HR'],
            ],
        ],

        'lms.course_publishing' => [   // old module: lms
            'name' => 'Publishing a new course',
            'module' => 'lms',
            'group' => 'lms.course_management',
            'objective' => 'Get a newly built course ready for learners',
            'trigger' => 'A course is drafted and content is uploaded',
            'completion' => 'The course is live and the intended audience has been enrolled',
            'steps' => [
                ['type' => 'task', 'title' => 'Review the course content for accuracy', 'actor' => 'Subject Matter Expert'],
                ['type' => 'approval', 'title' => 'Approve the course for release', 'actor' => 'Learning Lead'],
                ['type' => 'task', 'title' => 'Assign the course to the relevant audience', 'actor' => 'HR'],
                ['type' => 'notification', 'title' => 'Announce the course to enrolled learners', 'actor' => 'Notification'],
            ],
        ],

        'lms.certificate_dispute' => [   // old module: lms
            'name' => 'Handling a disputed assessment result',
            'module' => 'lms',
            'group' => 'lms.course_management',
            'objective' => "Resolve a learner's dispute over an assessment or certificate result",
            'trigger' => 'A learner raises a dispute about a recorded score',
            'completion' => 'The result stands or is corrected, and the learner has been told',
            'steps' => [
                ['type' => 'task', 'title' => "Record the dispute and the learner's reasoning", 'actor' => 'Learning Admin'],
                ['type' => 'task', 'title' => 'Re-check the submission against the marking guide', 'actor' => 'Subject Matter Expert'],
                ['type' => 'approval', 'title' => 'Approve any change to the recorded result', 'actor' => 'Learning Lead'],
                ['type' => 'notification', 'title' => 'Notify the learner of the outcome', 'actor' => 'Notification'],
            ],
        ],

        'task.project_kickoff' => [   // old module: task
            'name' => 'Kicking off a new project',
            'module' => 'task-management',
            'group' => 'task.project_management',
            'objective' => 'Get a new project from approval to its first tasks in flight',
            'trigger' => 'A project charter is proposed',
            'completion' => 'The project exists, has an owner, and its first tasks are assigned',
            'steps' => [
                ['type' => 'approval', 'title' => 'Approve the project charter and budget', 'actor' => 'Department Head'],
                ['type' => 'task', 'title' => 'Assign a project owner', 'actor' => 'Department Head'],
                ['type' => 'task', 'title' => 'Break the charter into the first set of tasks', 'actor' => 'Project Owner'],
                ['type' => 'task', 'title' => 'Assign the first tasks to the team', 'actor' => 'Project Owner'],
            ],
        ],

        'task.overdue_escalation' => [   // old module: task
            'name' => 'Escalating a significantly overdue task',
            'module' => 'task-management',
            'group' => 'task.project_management',
            'objective' => 'Get a badly overdue task either completed or formally reassigned',
            'trigger' => 'A task passes a set number of days overdue with no update',
            'completion' => 'The task is progressing again, reassigned, or formally closed with a reason recorded',
            'steps' => [
                ['type' => 'task', 'title' => 'Contact the assignee for a status update', 'actor' => 'Project Owner'],
                ['type' => 'task', 'title' => 'Record the reason for the delay', 'actor' => 'Project Owner'],
                ['type' => 'approval', 'title' => 'Approve reassignment or a revised due date', 'actor' => 'Department Head'],
                ['type' => 'task', 'title' => 'Update the task with the agreed outcome', 'actor' => 'Project Owner'],
            ],
        ],

        'events.consumer_stalled' => [   // old module: events (now Organizational Management)
            'name' => 'Investigating a stalled event consumer',
            'module' => 'organizational-management',
            'group' => 'events.platform_operations',
            'objective' => 'Get a consumer that has stopped processing events moving again',
            'trigger' => 'The Event Bus console shows a consumer with a growing pending or failed count',
            'completion' => 'The consumer is caught up, or the failure is understood and tracked',
            'steps' => [
                ['type' => 'task', 'title' => 'Check the Event Bus Failures tab for the error the consumer is reporting', 'actor' => 'Platform Admin'],
                ['type' => 'task', 'title' => 'Confirm whether the underlying cause has since been fixed', 'actor' => 'Platform Admin'],
                ['type' => 'approval', 'title' => 'Approve replaying the affected events, for a projector-kind consumer only', 'actor' => 'Platform Admin'],
                ['type' => 'task', 'title' => 'Confirm the pending count returns to normal', 'actor' => 'Platform Admin'],
            ],
        ],

        'events.scheduled_task_failure' => [   // old module: events (now Organizational Management)
            'name' => 'Responding to a failed scheduled task',
            'module' => 'organizational-management',
            'group' => 'events.platform_operations',
            'objective' => 'Get a scheduled task that failed its last run back to healthy',
            'trigger' => "The Scheduler console reports a task's last run as failed",
            'completion' => "The task's last run shows success, or the failure is escalated with detail attached",
            'steps' => [
                ['type' => 'task', 'title' => 'Read the failure detail on the Scheduler console', 'actor' => 'Platform Admin'],
                ['type' => 'task', 'title' => 'Identify whether the cause is data, configuration, or an outage', 'actor' => 'Platform Admin'],
                ['type' => 'approval', 'title' => 'Approve the fix before re-running', 'actor' => 'Platform Admin'],
                ['type' => 'task', 'title' => 'Run the task again and confirm it now succeeds', 'actor' => 'Platform Admin'],
            ],
        ],

        // ─── CRM had no template at all: these three are new ────────────────────────────────────────────────────────────────────────────────────

        // The one template with a real fork: a decision whose two answers lead to different steps, which the old one-line-per-step text could not say.
        'crm.lead_follow_up' => [
            'name' => 'Following up a new lead',
            'module' => 'crm',
            'group' => 'crm.sales_follow_up',
            'objective' => 'Make sure every new lead is contacted quickly and either moves forward or is closed with a reason',
            'trigger' => 'A new lead is assigned to a salesperson',
            'completion' => 'The lead is booked for a discovery call or closed with a reason',
            'steps' => [
                ['key' => 'contact', 'type' => 'task', 'title' => 'Make first contact', 'actor' => 'Sales owner', 'days' => 1],
                ['key' => 'interested', 'type' => 'decision', 'title' => 'Is the lead interested?', 'branches' => ['Yes' => 'book', 'No' => 'close']],
                ['key' => 'book', 'type' => 'task', 'title' => 'Book a discovery call', 'actor' => 'Sales owner', 'days' => 3, 'next' => 'end'],
                ['key' => 'close', 'type' => 'task', 'title' => 'Record why the lead was closed', 'actor' => 'Sales owner', 'days' => 1, 'next' => 'end'],
            ],
        ],

        'crm.quotation_approval' => [
            'name' => 'Approving a quotation before it is sent',
            'module' => 'crm',
            'group' => 'crm.sales_follow_up',
            'objective' => 'Get the pricing of a quotation approved before the customer sees it',
            'trigger' => 'A salesperson prepares a quotation',
            'completion' => 'The quotation has been sent and a follow-up has been made',
            'steps' => [
                ['type' => 'task', 'title' => 'Prepare the quotation', 'actor' => 'Sales owner', 'days' => 3],
                ['type' => 'approval', 'title' => 'Approve the pricing and discount', 'actor' => 'Sales manager'],
                ['type' => 'task', 'title' => 'Send the quotation to the customer', 'actor' => 'Sales owner', 'days' => 1],
                ['type' => 'wait_delay', 'title' => 'Wait before following up', 'days' => 3],
                ['type' => 'task', 'title' => 'Follow up with the customer', 'actor' => 'Sales owner', 'days' => 3],
            ],
        ],

        'crm.complaint_handling' => [
            'name' => 'Handling a customer complaint',
            'module' => 'crm',
            'group' => 'crm.customer_care',
            'objective' => 'Answer a complaint quickly, find the cause and tell the customer what was done',
            'trigger' => 'A customer complaint is received',
            'completion' => 'The complaint is closed and the customer has been told the outcome',
            'steps' => [
                ['type' => 'task', 'title' => 'Acknowledge the complaint to the customer', 'actor' => 'Support lead', 'days' => 1],
                ['type' => 'task', 'title' => 'Find the cause', 'actor' => 'Support lead', 'days' => 3],
                ['type' => 'approval', 'title' => 'Approve the resolution or compensation', 'actor' => 'Account manager'],
                ['type' => 'task', 'title' => 'Tell the customer the outcome', 'actor' => 'Support lead', 'days' => 1],
            ],
        ],
    ],
];
