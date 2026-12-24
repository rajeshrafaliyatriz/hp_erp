<?php

/**
 * Organisation: the structure and the settings of the organisation itself (centres, department structure, the organisation's profile and settings, email sender profiles).
 *
 * These types are written by the coverage floor from the route declarations in `../Routes/Organization.php` (no controller was changed). Departments are declared HERE, in the
 * Organisation section, because moving a department or naming its head changes the structure; the department's own library (policies, rules, SOPs, processes) is in HR
 * (`Catalogue/Hrms.php`).
 *
 * Secrets: a sender profile's password and any SMS / WhatsApp credential are never tracked. Those two provider screens have no single record, so their types state the sentence only.
 */

$on = ['1' => 'Active', '0' => 'Inactive'];
$center = ['module' => 'organization', 'sub_module' => 'Centres', 'tier' => 'business', 'subject' => 'center'];
$centerFields = [
    'name' => ['label' => 'Name'],
    'code' => ['label' => 'Code'],
    'city' => ['label' => 'City'],
    'state' => ['label' => 'State'],
    'head_user_id' => ['label' => 'Head of the centre', 'type' => 'reference', 'ref' => 'user', 'kind' => 'assignment'],
    'status' => ['label' => 'Status', 'type' => 'status', 'kind' => 'status', 'map' => $on],
    'sort_order' => ['label' => 'Position in lists', 'type' => 'number'],
];

$department = ['module' => 'organization', 'sub_module' => 'Departments', 'tier' => 'business', 'subject' => 'department'];

$sisterCompany = ['module' => 'organization', 'sub_module' => 'Organisation profile', 'tier' => 'business', 'subject' => 'sister_company'];

$sender = ['module' => 'organization', 'sub_module' => 'Email delivery', 'tier' => 'business', 'subject' => 'sender_profile'];
$senderFields = [
    'label' => ['label' => 'Name'],
    'module_key' => ['label' => 'Used for'],
    'gmail' => ['label' => 'Sender address'],
    'from_name' => ['label' => 'Sender name'],
    'server_address' => ['label' => 'Mail server'],
    'port' => ['label' => 'Port'],
];

return [
    // ---- Events the controllers ALREADY write through the event store, with no catalogue entry --------------------------------------------------------------------------------
    // Without an entry these land in the module `department` / `employee_reporting_line` (an event type's first word), which belongs to no module view: the department screens
    // would be written but invisible in the Organisation view. The entry only gives them their section and a readable sentence; no controller or writer changes.
    'department.changed' => $department + ['label' => 'Department added or changed', 'changes' => false, 'summary' => '{actor} added or changed the department {subject}'],
    'department.merged' => $department + ['label' => 'Department merged', 'changes' => false, 'summary' => '{actor} merged the department {subject} into another department'],
    'employee_reporting_line.changed' => [
        'module' => 'organization', 'sub_module' => 'Reporting lines', 'tier' => 'business', 'label' => 'Reporting manager changed', 'subject' => 'employee', 'changes' => false,
        'summary' => '{actor} changed the reporting manager of {subject}',
    ],

    // ---- Centres ------------------------------------------------------------------------------------------------------------------------------------------------------------
    'organization.center_created' => $center + ['label' => 'Centre added', 'summary' => '{actor} added the centre {subject}', 'fields' => $centerFields],
    'organization.center_updated' => $center + ['label' => 'Centre changed', 'summary' => '{actor} changed the centre {subject}', 'fields' => $centerFields],
    'organization.center_deleted' => $center + ['label' => 'Centre deleted', 'changes' => false, 'summary' => '{actor} deleted the centre {subject}'],

    // ---- Department structure ------------------------------------------------------------------------------------------------------------------------------------------------
    'organization.department_deleted' => $department + [
        'label' => 'Department deleted', 'changes' => false, 'summary' => '{actor} deleted the department {subject}, with any sub-departments under it (their people are now unassigned)',
    ],
    'organization.department_head_changed' => $department + [
        'label' => 'Department head changed', 'summary' => '{actor} changed the head of the department {subject} from {old:head_user_id|nobody} to {new:head_user_id|nobody}',
        'fields' => ['head_user_id' => ['label' => 'Department head', 'type' => 'reference', 'ref' => 'user', 'kind' => 'assignment']],
    ],
    // The reporting-line screen names the department in the body, not in the path, so this one states the sentence only.
    'organization.department_head_set' => [
        'module' => 'organization', 'sub_module' => 'Departments', 'tier' => 'business', 'label' => 'Department head changed', 'changes' => false,
        'summary' => '{actor} changed the head of a department from the reporting-line screen',
    ],
    'organization.department_moved' => $department + [
        'label' => 'Department moved', 'summary' => '{actor} moved the department {subject} under {new:parent_id|the top level}',
        'fields' => ['parent_id' => ['label' => 'Parent department', 'type' => 'reference', 'ref' => 'department', 'kind' => 'relationship']],
    ],
    // Moving a department one place up or down only changes its position in a list.
    'organization.department_reordered' => [
        'module' => 'organization', 'sub_module' => 'Departments', 'tier' => 'activity', 'label' => 'Department moved in the list', 'changes' => false,
        'summary' => '{actor} moved a department up or down in the list',
    ],

    // ---- Organisation profile and settings -----------------------------------------------------------------------------------------------------------------------------------
    // Saved as one upsert (no old image to compare), so the row names the organisation and says what was done; the legal details are not copied into the log.
    'organization.profile_saved' => [
        'module' => 'organization', 'sub_module' => 'Organisation profile', 'tier' => 'business', 'label' => 'Organisation profile saved', 'subject' => 'organisation_profile', 'changes' => false,
        'summary' => '{actor} saved the organisation profile {subject}',
    ],
    // Sister companies, added, changed and removed one at a time (SisterCompanyController writes these itself). The log names the company and copies nothing else: no GSTIN, PAN or address.
    'organization.sister_company_added' => $sisterCompany + ['label' => 'Sister company added', 'changes' => false, 'summary' => '{actor} added the sister company {subject}'],
    'organization.sister_company_changed' => $sisterCompany + ['label' => 'Sister company changed', 'changes' => false, 'summary' => '{actor} changed the sister company {subject}'],
    'organization.sister_company_removed' => $sisterCompany + ['label' => 'Sister company removed', 'changes' => false, 'summary' => '{actor} removed the sister company {subject}'],
    // Twelve settings (week start, currency, password rules, sign-in policy...) are kept as separate rows: one save can touch several, so no single record is compared.
    'organization.settings_changed' => [
        'module' => 'organization', 'sub_module' => 'Organisation settings', 'tier' => 'business', 'label' => 'Organisation settings changed', 'changes' => false,
        'summary' => '{actor} changed the organisation settings (working days, formats, password and sign-in rules)',
    ],
    'organization.standard_roles_created' => [
        'module' => 'organization', 'sub_module' => 'Setup', 'tier' => 'business', 'label' => 'Standard roles created', 'changes' => false,
        'summary' => '{actor} created the standard roles of the organisation (nobody was assigned to them)',
    ],

    // ---- Email delivery: sender profiles (the password is never tracked) -----------------------------------------------------------------------------------------------------
    'organization.sender_profile_created' => $sender + ['label' => 'Email sender profile added', 'summary' => '{actor} added the email sender profile {subject}', 'fields' => $senderFields],
    'organization.sender_profile_updated' => $sender + ['label' => 'Email sender profile changed', 'summary' => '{actor} changed the email sender profile {subject}', 'fields' => $senderFields],
    'organization.sender_profile_deleted' => $sender + ['label' => 'Email sender profile removed', 'changes' => false, 'summary' => '{actor} removed the email sender profile {subject}'],
    'organization.sms_provider_changed' => [
        'module' => 'organization', 'sub_module' => 'Email delivery', 'tier' => 'business', 'label' => 'SMS provider setting changed', 'changes' => false,
        'summary' => '{actor} changed the SMS provider setting of the organisation (credentials are not shown)',
    ],
    'organization.whatsapp_provider_changed' => [
        'module' => 'organization', 'sub_module' => 'Email delivery', 'tier' => 'business', 'label' => 'WhatsApp provider setting changed', 'changes' => false,
        'summary' => '{actor} changed the WhatsApp provider setting of the organisation (credentials are not shown)',
    ],
];
