<?php

/**
 * Getting started (Platform Services, Onboarding): the three things a person can do BY HAND to a step. Everything else in Onboarding is read from real data and writes
 * nothing, so nothing else is audited. The module key is `getting_started`, deliberately not `onboarding`, which belongs to Talent Management's hiring screens.
 *
 * `skip` and `acknowledge` are the two manual states a step can be left in; `reopen` removes either. The writer is OnboardingService, inside the transaction that changes the
 * state row, so a state that did not save leaves no audit row.
 */
return [
    'getting_started.step_skipped' => [
        'module' => 'getting_started', 'sub_module' => 'Setup steps', 'tier' => 'business', 'label' => 'Step skipped', 'subject' => 'onboarding_step', 'changes' => false,
        'summary' => '{actor} skipped the step "{with:title|?}" ({with:note|no reason given})',
    ],
    'getting_started.step_acknowledged' => [
        'module' => 'getting_started', 'sub_module' => 'Setup steps', 'tier' => 'activity', 'label' => 'Step marked as read', 'subject' => 'onboarding_step', 'changes' => false,
        'summary' => '{actor} marked the step "{with:title|?}" as read',
    ],
    'getting_started.step_reopened' => [
        'module' => 'getting_started', 'sub_module' => 'Setup steps', 'tier' => 'business', 'label' => 'Step reopened', 'subject' => 'onboarding_step', 'changes' => false,
        'summary' => '{actor} reopened the step "{with:title|?}"',
    ],
];
