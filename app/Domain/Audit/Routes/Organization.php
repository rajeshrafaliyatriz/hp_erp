<?php

/**
 * Organisation (centres, department structure, profile, settings, email delivery): the change routes the coverage floor reads the record for (see Floor/RouteDeclarations.php
 * for what each key means). The events are the types of `../Catalogue/Organization.php`. No controller is edited.
 *
 * Not declared on purpose, because the controller already writes its own event: department create/update/duplicate/merge/assign/unassign, reporting-line assign and bulk assign
 * (EventRecorder), module enablement, role data scope, organisation creation and user sign-up.
 */

$tenant = 'sub_institute_id';
$center = ['table' => 'org_locations', 'tenant' => $tenant, 'label' => ['name']];
$department = ['table' => 'hrms_departments', 'tenant' => $tenant, 'label' => ['department']];
$sender = ['table' => 'smtp_details', 'tenant' => $tenant, 'label' => ['label']];

return [
    // ---- Centres -----------------------------------------------------------------------------------------------------------------------------------------------------------
    'DELETE api/org-locations/{id}' => $center + ['type' => 'organization.center_deleted'],
    'POST api/org-locations' => $center + ['type' => 'organization.center_created', 'create' => true],
    'PUT api/org-locations/{id}' => $center + ['type' => 'organization.center_updated'],

    // ---- Department structure ----------------------------------------------------------------------------------------------------------------------------------------------
    'DELETE api/departments-management/{departments_management}' => $department + ['type' => 'organization.department_deleted', 'param' => 'departments_management'],
    'PATCH api/departments-management/{id}/head' => $department + ['type' => 'organization.department_head_changed'],
    'PATCH api/departments-management/{id}/parent' => $department + ['type' => 'organization.department_moved'],
    'POST api/departments-management/reorder' => ['type' => 'organization.department_reordered'],
    'POST api/reporting-line/department-head' => ['type' => 'organization.department_head_set'],

    // ---- Profile, settings, setup -------------------------------------------------------------------------------------------------------------------------------------------
    'POST api/organization/profile' => ['type' => 'organization.profile_saved', 'table' => 'org_details', 'tenant' => $tenant, 'label' => ['legal_name']],
    'PUT api/organization/settings' => ['type' => 'organization.settings_changed'],
    'POST api/organization/setup/roles' => ['type' => 'organization.standard_roles_created'],

    // ---- Email delivery (the password and every provider credential are never tracked) -------------------------------------------------------------------------------------
    'DELETE api/organization/delivery/profiles/{id}' => $sender + ['type' => 'organization.sender_profile_deleted'],
    'POST api/organization/delivery/profiles' => $sender + ['type' => 'organization.sender_profile_created', 'create' => true],
    'PUT api/organization/delivery/profiles/{id}' => $sender + ['type' => 'organization.sender_profile_updated'],
    'POST api/organization/delivery/sms' => ['type' => 'organization.sms_provider_changed'],
    'PUT api/organization/delivery/sms/status' => ['type' => 'organization.sms_provider_changed'],
    'DELETE api/organization/delivery/sms' => ['type' => 'organization.sms_provider_changed'],
    'POST api/organization/delivery/whatsapp' => ['type' => 'organization.whatsapp_provider_changed'],
    'PUT api/organization/delivery/whatsapp/status' => ['type' => 'organization.whatsapp_provider_changed'],
    'DELETE api/organization/delivery/whatsapp' => ['type' => 'organization.whatsapp_provider_changed'],
];
