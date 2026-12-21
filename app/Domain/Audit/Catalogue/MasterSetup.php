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
];
