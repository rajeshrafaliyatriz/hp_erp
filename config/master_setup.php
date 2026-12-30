<?php

/*
|--------------------------------------------------------------------------
| Platform Services > Master Setup
|--------------------------------------------------------------------------
|
| docs/platform-services/master-setup/PLAN-APPROVED-2026-12-21.md. Master Setup is one place where an organisation sets a business policy on a screen and the real modules obey it.
|
| `areas`: the classes that declare an area (what it is called, what can be set, which code reads each setting). An area listed here is SHOWN only when every reader it names exists
| (`AreaRegistry::visible`): a declared but unfinished area is invisible, so there is no half-built row and no setting that is stored and never read.
|
| `rights`: the hidden menu row that holds the right to use Master Setup (made by migration 2027_01_22_100100) and the template of the module rows it is accepted next to, exactly as
| Field settings and Communication do. The gate is only the DOOR; every controller asks again for the area it is about (`MasterSetupRights`).
*/

return [
    'areas' => [
        App\Domain\MasterSetup\Areas\LeavePolicyArea::class,
        App\Domain\MasterSetup\Areas\ProbationNoticeArea::class,
        App\Domain\MasterSetup\Areas\CapabilityScaleArea::class,
        App\Domain\MasterSetup\Areas\TaskPrioritySlaArea::class,
        App\Domain\MasterSetup\Areas\RatingScaleArea::class,
        App\Domain\MasterSetup\Areas\CredentialRemindersArea::class,
        App\Domain\MasterSetup\Areas\HiringStagesArea::class,
        // ---- BEGIN Talent interviewer programme, wave 4, slice S8a (28 Dec 2026): the interview rules, per organisation ----
        App\Domain\MasterSetup\Areas\InterviewRulesArea::class,
        // ---- END slice S8a ----
        // ---- BEGIN S2 / E (30 Dec 2026): what happens to a person's access when they leave ----
        App\Domain\MasterSetup\Areas\LeavingRulesArea::class,
        // ---- END S2 / E ----
        App\Domain\MasterSetup\Areas\OutreachLimitsArea::class,
        App\Domain\MasterSetup\Areas\DocumentNumbersArea::class,
        App\Domain\MasterSetup\Areas\SalesTermsArea::class,
        App\Domain\MasterSetup\Areas\LossReasonsArea::class,
        App\Domain\MasterSetup\Areas\DealOutcomesArea::class,
        App\Domain\MasterSetup\Areas\DesignationGradesArea::class,
        App\Domain\MasterSetup\Areas\DocumentRetentionArea::class,
    ],

    'rights' => [
        'link' => '/platform-services/master-setup',
        'module_template' => '/platform-services/workflow?module={module}',
    ],

    /*
    | HUBS: things that belong to an organisation's setup but already have a good editor of their own. Master Setup lists them next to its own areas and opens the real editor; it never
    | copies their data, so there is never a second place where the same thing can be changed. `href` is a front-end path.
    */
    'hubs' => [
        ['key' => 'hrms.leave_types', 'module' => 'hrms', 'title' => 'Leave types and holidays', 'purpose' => 'The kinds of leave, the weekly offs and the holiday calendar.', 'href' => '/module/hrit-solutions/leave-management/leave-configuration'],
        ['key' => 'hrms.approvals', 'module' => 'hrms', 'title' => 'Who approves leave', 'purpose' => 'The approval steps, in Workflows.', 'href' => '/platform-services/workflow?module=hrms'],
        ['key' => 'crm.support_times', 'module' => 'crm', 'title' => 'Support response times and who is told', 'purpose' => 'The time to give a first reply to a ticket and the time to finish it, for each priority, and who is warned when a reply is late, in Field settings.', 'href' => '/platform-services/fields-configuration?module=crm&tab=sla-policies'],
    ],
];
