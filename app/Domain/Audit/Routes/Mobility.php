<?php

/**
 * Talent Management > Mobility and succession: the change routes of the internal job board, applications, transfers, promotions, succession plans and talent pools (see
 * Floor/RouteDeclarations.php). Types: `../Catalogue/Mobility.php`. No controller is edited.
 *
 * NOT declared on purpose: POST api/mobility/pools/{id}/members and DELETE api/mobility/pools/{id}/members/{userId} - the controller writes its own `talent_pool_member.changed` event
 * (EventRecorder), so the floor stays silent for them (and `s_mobility_talent_pool_members` has no organisation column, so no value could be read there anyway).
 * A request that COMPLETES a promotion or a transfer also writes the shared `employee.role_assigned` event itself (EventRecorder): the floor is silent for that request too, and the
 * event is filed under HR, not under Mobility (see the report). Every other promotion or transfer request is covered by the declarations below.
 */

$tenant = 'sub_institute_id';

$job = ['table' => 's_mobility_jobs', 'tenant' => $tenant, 'label' => ['title']];
$application = ['table' => 's_mobility_applications', 'tenant' => $tenant, 'label' => [], 'label_ref' => ['user_id' => 'user']];
$transfer = ['table' => 's_mobility_transfers', 'tenant' => $tenant, 'label' => [], 'label_ref' => ['user_id' => 'user']];
$promotion = ['table' => 's_mobility_promotions', 'tenant' => $tenant, 'label' => [], 'label_ref' => ['user_id' => 'user']];
$succession = ['table' => 's_mobility_succession_plans', 'tenant' => $tenant, 'label' => [], 'label_ref' => ['successor_user_id' => 'user']];
$pool = ['table' => 's_mobility_talent_pools', 'tenant' => $tenant, 'label' => ['name']];

return [
    // ---- the internal job board -------------------------------------------------------------------------------------------------------------------------------------------
    'POST api/mobility/jobs' => $job + ['type' => 'mobility.job_created', 'create' => true],
    'PUT api/mobility/jobs/{id}' => $job + ['type' => 'mobility.job_updated'],
    'DELETE api/mobility/jobs/{id}' => $job + ['type' => 'mobility.job_deleted'],

    // ---- applications ----------------------------------------------------------------------------------------------------------------------------------------------------
    'POST api/mobility/applications' => $application + ['type' => 'mobility.application_created', 'create' => true],
    'PUT api/mobility/applications/{id}' => $application + ['type' => 'mobility.application_status_changed'],

    // ---- transfers -------------------------------------------------------------------------------------------------------------------------------------------------------
    'POST api/mobility/transfers' => $transfer + ['type' => 'mobility.transfer_created', 'create' => true],
    'PUT api/mobility/transfers/{id}' => $transfer + ['type' => 'mobility.transfer_status_changed'],
    'POST api/mobility/transfers/{id}/completion-decision' => $transfer + ['type' => 'mobility.transfer_completion_decided'],

    // ---- promotions ------------------------------------------------------------------------------------------------------------------------------------------------------
    'POST api/mobility/promotions' => $promotion + ['type' => 'mobility.promotion_created', 'create' => true],
    'PUT api/mobility/promotions/{id}' => $promotion + ['type' => 'mobility.promotion_status_changed'],

    // ---- succession plans ------------------------------------------------------------------------------------------------------------------------------------------------
    'POST api/mobility/successions' => $succession + ['type' => 'mobility.succession_created', 'create' => true],
    'PUT api/mobility/successions/{id}' => $succession + ['type' => 'mobility.succession_updated'],
    'DELETE api/mobility/successions/{id}' => $succession + ['type' => 'mobility.succession_deleted'],

    // ---- talent pools ----------------------------------------------------------------------------------------------------------------------------------------------------
    'POST api/mobility/pools' => $pool + ['type' => 'mobility.pool_created', 'create' => true],
];
