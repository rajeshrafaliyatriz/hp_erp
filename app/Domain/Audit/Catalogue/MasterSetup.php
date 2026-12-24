<?php

/**
 * Platform Services > Master Setup: a business policy of an organisation was set, replaced, ended for one department, category or person, or switched on for the module that obeys it.
 *
 * One event per save. The subject is the POLICY as an administrator knows it ("Leave policy"), and the change is written as the policy's own sentences (what it said, what it says now),
 * not as a list of internal keys, so the Audit Log reads like the screen does. The writer is `App\Domain\MasterSetup\MasterSetupAudit`, called inside the transaction that makes the change.
 */

$definition = [
    'module' => 'platform', 'sub_module' => 'Master setup', 'tier' => 'business', 'subject' => 'master_setup_policy',
];

return [
    'master_setup.policy_saved' => $definition + [
        'label' => 'Policy saved',
        'summary' => '{actor} saved the {subject} for {with:applies_to} from {with:effective_from}',
        'fields' => [
            'policy' => ['label' => 'What it says'],
            'effective_from' => ['label' => 'Starts on'],
        ],
    ],

    'master_setup.policy_ended' => $definition + [
        'label' => 'Policy ended for one group',
        'summary' => '{actor} ended the {subject} for {with:applies_to} from {with:effective_from}; they follow the wider policy again',
        'fields' => [
            'policy' => ['label' => 'What it said'],
        ],
    ],

    'master_setup.engine_turned_on' => $definition + [
        'label' => 'Policy turned on',
        'summary' => '{actor} turned the {subject} on from {with:effective_from}; from then the module follows it',
        'fields' => [
            'people' => ['label' => 'People covered'],
        ],
    ],

    'master_setup.engine_turned_off' => $definition + [
        'label' => 'Policy turned off',
        'summary' => '{actor} turned the {subject} off from {with:effective_from}; the module goes back to how it worked before',
        'changes' => false,
    ],

    // Cashing in leave days (Track 5B). The subject is the PERSON whose days they are, so the event shows in their history and in the Leave views. The reason a person typed is never recorded
    // (free text can hold health or family details); the days, the leave type and what was decided are.
    'master_setup.encashment_requested' => [
        'module' => 'leave', 'sub_module' => 'Leave encashment', 'tier' => 'business', 'label' => 'Leave days asked to be cashed in', 'subject' => 'employee', 'changes' => false,
        'summary' => '{actor} asked to cash in {with:days|some days} of {with:leave_type|leave} for {subject}',
    ],

    'master_setup.encashment_decided' => [
        'module' => 'leave', 'sub_module' => 'Leave encashment', 'tier' => 'business', 'label' => 'Request to cash in leave decided', 'subject' => 'employee',
        'summary' => '{actor} decided the request of {subject} to cash in {with:days|some days} of {with:leave_type|leave}: {with:outcome|decided}',
        'fields' => [
            'status' => ['label' => 'Request status', 'type' => 'status', 'kind' => 'status', 'map' => ['pending' => 'Waiting', 'approved' => 'Approved', 'rejected' => 'Rejected']],
        ],
    ],

    'master_setup.encashment_cancelled' => [
        'module' => 'leave', 'sub_module' => 'Leave encashment', 'tier' => 'business', 'label' => 'Request to cash in leave withdrawn', 'subject' => 'employee',
        'summary' => '{actor} withdrew the request to cash in {with:days|some days} of {with:leave_type|leave}',
        'fields' => [
            'status' => ['label' => 'Request status', 'type' => 'status', 'kind' => 'status', 'map' => ['pending' => 'Waiting', 'cancelled' => 'Withdrawn']],
        ],
    ],
];
