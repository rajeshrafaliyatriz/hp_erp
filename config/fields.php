<?php

/*
|--------------------------------------------------------------------------
| Field settings: the entity registry (Platform Services > Field settings)
|--------------------------------------------------------------------------
|
| Docs/platform-services/field-settings/CONTRACT.md section 2. ONE entry per kind of record that can carry custom fields, declared once by a developer; everything else (the editor's
| record picker, the forms, the list columns, the filters, the guard, the generic value routes, the access checks) reads THIS and nothing else. It replaces the two hand-kept lists that
| used to say which tables may carry a field (`platform_services.custom_field_tables` and the `match` in CustomFieldValueController), which had already drifted once. That older config
| entry stays where it is: it is read by other code and is Workflows' file.
|
| WHAT "NO DEVELOPER NEEDED" HONESTLY MEANS. Defining, changing, hiding, offering, ordering and scoping a field on any entry below needs no code and no deploy. Teaching the product a NEW
| kind of record is one entry here, the form that renders it, and (for "required" to be real) one `guard` entry; `FieldRegistryTest` fails for an entry with no owner check.
|
| KEYS OF AN ENTRY
|   label / plural          the words on the screen ("Employee", "Employees")
|   module                  the Platform Services module key (`?module=` on the Field settings page pins the editor to the records of one module; also the key of the module's rights row)
|   module_label            the module's name as the sidebar shows it, and sub_module the sidebar path (from the menu tree: the census `entities.csv`)
|   table / id_column       where a record lives
|   org_column              the column that says which organisation a record belongs to (always `sub_institute_id` today)
|   deleted_column          a soft-delete column: a deleted record is not a record (null when the table has none)
|   exclude_when_set        a column that, when it holds a value, means "this row is not a record" (a group delegate's login in `tbluser`); only applied when the column exists on the host
|   policy                  WHO may see and change a RECORD of this kind (see RecordPolicies): `role_set`, `menu_right` or `leave`
|   surfaces                where a field can appear: create, edit, detail (a record's own page), list (a table column), filter, export; the value is the screen's name for a person
|   sections                where a field can be placed on the form, in order; `default_section` is where a new field lands
|   guard                   the host routes whose save carries `custom_fields` (method, route URI as `route:list` prints it, the surface it is, and for a create where the new id is in the reply)
|   built_in                the entity's own fields as the form shows them (label + section), only what the editor needs to show a field's neighbours; never invented
*/

return [

    /*
    | The Platform Services modules the editor groups records under, by the SAME keys `?module=` and the modules' rights rows use (so a module's own page can pin the editor to its records).
    | Only the label is written here; an entity's own `module_label` / `sub_module` stay what the sidebar calls the screen.
    */
    'modules' => [
        'organization' => 'Organisation',
        'hrms' => 'HR and leave',
        'talent' => 'Talent',
        'lms' => 'Learning',
        'competency' => 'Capability',
        'task' => 'Tasks',
        'crm' => 'Sales, marketing and support',
    ],

    'entities' => [

        // ── Organisation > People ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────────
        'tbluser' => [
            'label' => 'Employee',
            'plural' => 'Employees',
            'module' => 'organization',
            'module_label' => 'Organizational Management',
            'sub_module' => 'User Management > Employee Directory',
            'table' => 'tbluser',
            'id_column' => 'id',
            'org_column' => 'sub_institute_id',
            'deleted_column' => 'deleted_at',
            // The marker of a group delegate's login: nobody, not even a branch administrator, opens one as an employee (EmployeeDirectoryController::findForTenant).
            'exclude_when_set' => 'group_home_user_id',
            // Mirrors the host routes' `profile:admin,hr`; a person may also see their own record.
            'policy' => [
                'type' => 'role_set',
                'view' => ['administrator', 'hr_manager', 'hr_executive'],
                'edit' => ['administrator', 'hr_manager', 'hr_executive'],
                'self_view' => true,
            ],
            'surfaces' => [
                'create' => 'Add employee',
                'edit' => 'Edit employee',
                'detail' => 'Employee profile',
                'list' => 'Employee directory',
                'filter' => 'Employee directory filters',
                'export' => 'Employee directory export',
            ],
            // The six steps of the Add employee wizard (the last, "Review", shows everything and takes no field of its own); Edit employee shows the same sections under Personal information.
            'sections' => [
                'personal' => 'Personal details',
                'employment' => 'Employment',
                'address' => 'Address',
                'reporting_bank' => 'Reporting & bank',
                'attendance' => 'Attendance',
                'additional' => 'Additional details',
            ],
            'default_section' => 'additional',
            'guard' => [
                ['method' => 'POST', 'uri' => 'api/employees-management', 'surface' => 'create', 'id_from' => 'data.id'],
                ['method' => 'PUT', 'uri' => 'api/employees-management/{id}', 'surface' => 'edit'],
            ],
            // Read from components/domain/organization/employee-directory-parts/add-employee-sheet.tsx (the `field(...)` calls), 15 Dec 2026.
            'built_in' => [
                ['label' => 'First Name', 'section' => 'personal'],
                ['label' => 'Last Name', 'section' => 'personal'],
                ['label' => 'Corporate Email', 'section' => 'personal'],
                ['label' => 'Phone Number', 'section' => 'personal'],
                ['label' => 'Date of Birth', 'section' => 'personal'],
                ['label' => 'Employee Number', 'section' => 'employment'],
                ['label' => 'Joined Date', 'section' => 'employment'],
                ['label' => 'Experience (years)', 'section' => 'employment'],
                ['label' => 'Street Address', 'section' => 'address'],
                ['label' => 'City', 'section' => 'address'],
                ['label' => 'Pincode / Postal Code', 'section' => 'address'],
                ['label' => 'Bank Name', 'section' => 'reporting_bank'],
                ['label' => 'Branch', 'section' => 'reporting_bank'],
            ],
        ],

        // ── HR > Leave ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────
        // Organisation > Centers: a place inside one institute, maintained from the existing Center Master dialog.
        'org_locations' => [
            'label' => 'Center',
            'plural' => 'Centers',
            'module' => 'organization',
            'module_label' => 'Organizational Management',
            'sub_module' => 'Organization Setup > Centers',
            'table' => 'org_locations',
            'id_column' => 'id',
            'org_column' => 'sub_institute_id',
            'deleted_column' => 'deleted_at',
            'exclude_when_set' => null,
            'policy' => [
                'type' => 'role_set',
                'view' => ['administrator', 'hr_manager', 'hr_executive'],
                'edit' => ['administrator', 'hr_manager', 'hr_executive'],
            ],
            'surfaces' => [
                'create' => 'Add center',
                'edit' => 'Edit center',
            ],
            'sections' => ['details' => 'Additional details'],
            'default_section' => 'details',
            'guard' => [
                ['method' => 'POST', 'uri' => 'api/org-locations', 'surface' => 'create', 'id_from' => 'data.id'],
                ['method' => 'PUT', 'uri' => 'api/org-locations/{id}', 'surface' => 'edit'],
            ],
            'built_in' => [
                ['label' => 'Center Name', 'section' => 'details'],
                ['label' => 'Code', 'section' => 'details'],
                ['label' => 'Address', 'section' => 'details'],
                ['label' => 'City', 'section' => 'details'],
                ['label' => 'State', 'section' => 'details'],
                ['label' => 'Pincode', 'section' => 'details'],
                ['label' => 'Phone', 'section' => 'details'],
                ['label' => 'Email', 'section' => 'details'],
                ['label' => 'Center Manager', 'section' => 'details'],
                ['label' => 'Active', 'section' => 'details'],
            ],
        ],

        // Organisation > Organization Profile: the existing API upserts the singleton statutory row.
        'org_details' => [
            'label' => 'Organization profile',
            'plural' => 'Organization profiles',
            'module' => 'organization',
            'module_label' => 'Organizational Management',
            'sub_module' => 'Organization Setup > Organization Profile',
            'table' => 'org_details',
            'id_column' => 'id',
            'org_column' => 'sub_institute_id',
            'deleted_column' => null,
            'exclude_when_set' => null,
            'policy' => [
                'type' => 'role_set',
                'view' => ['administrator', 'hr_manager', 'hr_executive'],
                'edit' => ['administrator', 'hr_manager', 'hr_executive'],
            ],
            'surfaces' => [
                'create' => 'Add organization profile',
                'edit' => 'Edit organization profile',
            ],
            'sections' => ['details' => 'Additional details'],
            'default_section' => 'details',
            'guard' => [
                ['method' => 'POST', 'uri' => 'api/organization/profile', 'surface' => 'create', 'id_from' => 'data.id', 'record_lookup' => 'organisation'],
            ],
            'built_in' => [
                ['label' => 'Company Name', 'section' => 'details'],
                ['label' => 'Company Code', 'section' => 'details'],
                ['label' => 'Registration Number', 'section' => 'details'],
                ['label' => 'Industry', 'section' => 'details'],
                ['label' => 'Organization Type', 'section' => 'details'],
                ['label' => 'Website', 'section' => 'details'],
                ['label' => 'Email Address', 'section' => 'details'],
                ['label' => 'Phone Number', 'section' => 'details'],
                ['label' => 'Registered Address', 'section' => 'details'],
            ],
        ],

        // Organisation > Shift Master: the existing named-shift manager and directory assignment action.
        'hrms_shifts' => [
            'label' => 'Shift',
            'plural' => 'Shifts',
            'module' => 'organization',
            'module_label' => 'Organizational Management',
            'sub_module' => 'Organization Setup > Shift Master',
            'table' => 'hrms_shifts',
            'id_column' => 'id',
            'org_column' => 'sub_institute_id',
            'deleted_column' => 'deleted_at',
            'exclude_when_set' => null,
            'policy' => [
                'type' => 'role_set',
                'view' => ['administrator', 'hr_manager', 'hr_executive'],
                'edit' => ['administrator', 'hr_manager', 'hr_executive'],
            ],
            'surfaces' => [
                'create' => 'Add shift',
                'edit' => 'Edit shift',
            ],
            'sections' => ['details' => 'Additional details'],
            'default_section' => 'details',
            'guard' => [
                ['method' => 'POST', 'uri' => 'api/shifts', 'surface' => 'create', 'id_from' => 'data.id'],
                ['method' => 'POST', 'uri' => 'api/shifts/assign', 'surface' => 'edit', 'id_from_input' => 'shift_id'],
                ['method' => 'PUT', 'uri' => 'api/shifts/{id}', 'surface' => 'edit'],
            ],
            'built_in' => [
                ['label' => 'Shift Name', 'section' => 'details'],
                ['label' => 'Code', 'section' => 'details'],
                ['label' => 'Start Time', 'section' => 'details'],
                ['label' => 'End Time', 'section' => 'details'],
                ['label' => 'Break (minutes)', 'section' => 'details'],
                ['label' => 'Grace for late arrival (minutes)', 'section' => 'details'],
                ['label' => 'Colour', 'section' => 'details'],
                ['label' => 'Description', 'section' => 'details'],
                ['label' => 'Active', 'section' => 'details'],
            ],
        ],

        // Organisation > Department Management: the existing department wizard and edit dialog.
        'hrms_departments' => [
            'label' => 'Department',
            'plural' => 'Departments',
            'module' => 'organization',
            'module_label' => 'Organizational Management',
            'sub_module' => 'Organization Setup > Department Management',
            'table' => 'hrms_departments',
            'id_column' => 'id',
            'org_column' => 'sub_institute_id',
            'deleted_column' => 'deleted_at',
            'exclude_when_set' => null,
            'policy' => [
                'type' => 'role_set',
                'view' => ['administrator', 'hr_manager', 'hr_executive'],
                'edit' => ['administrator', 'hr_manager', 'hr_executive'],
            ],
            'surfaces' => [
                'create' => 'Add department',
                'edit' => 'Edit department',
            ],
            'sections' => ['details' => 'Additional details'],
            'default_section' => 'details',
            'guard' => [
                ['method' => 'POST', 'uri' => 'api/departments-management', 'surface' => 'create', 'id_from' => 'data.id'],
                ['method' => 'PUT', 'uri' => 'api/departments-management/{departments_management}', 'surface' => 'edit', 'id_param' => 'departments_management'],
                ['method' => 'PATCH', 'uri' => 'api/departments-management/{departments_management}', 'surface' => 'edit', 'id_param' => 'departments_management'],
                ['method' => 'DELETE', 'uri' => 'api/departments-management/{departments_management}', 'surface' => 'edit', 'id_param' => 'departments_management'],
                ['method' => 'POST', 'uri' => 'api/departments-management/{id}/duplicate', 'surface' => 'edit'],
                ['method' => 'POST', 'uri' => 'api/departments-management/{id}/employees', 'surface' => 'edit'],
                ['method' => 'DELETE', 'uri' => 'api/departments-management/{id}/employees', 'surface' => 'edit'],
                ['method' => 'POST', 'uri' => 'api/departments-management/{id}/merge', 'surface' => 'edit'],
                ['method' => 'PATCH', 'uri' => 'api/departments-management/{id}/head', 'surface' => 'edit'],
                ['method' => 'PATCH', 'uri' => 'api/departments-management/{id}/parent', 'surface' => 'edit'],
                ['method' => 'POST', 'uri' => 'api/departments-management/reorder', 'surface' => 'edit'],
                ['method' => 'POST', 'uri' => 'api/reporting-line/assign', 'surface' => 'edit'],
                ['method' => 'POST', 'uri' => 'api/reporting-line/bulk', 'surface' => 'edit'],
                ['method' => 'POST', 'uri' => 'api/reporting-line/department-head', 'surface' => 'edit'],
            ],
            'built_in' => [
                ['label' => 'Department Name', 'section' => 'details'],
                ['label' => 'Department Code', 'section' => 'details'],
                ['label' => 'Center', 'section' => 'details'],
                ['label' => 'Parent Department', 'section' => 'details'],
                ['label' => 'Description', 'section' => 'details'],
            ],
        ],

        // Organisation > Department Management: the existing Policies tab form.
        'department_policies' => [
            'label' => 'Department policy',
            'plural' => 'Department policies',
            'module' => 'organization',
            'module_label' => 'Organizational Management',
            'sub_module' => 'Organization Setup > Department Management',
            'table' => 'department_policies',
            'id_column' => 'id',
            'org_column' => 'sub_institute_id',
            'deleted_column' => 'deleted_at',
            'exclude_when_set' => null,
            'policy' => [
                'type' => 'role_set',
                'view' => ['administrator', 'hr_manager', 'hr_executive'],
                'edit' => ['administrator', 'hr_manager', 'hr_executive'],
            ],
            'surfaces' => [
                'create' => 'Add policy',
                'edit' => 'Edit policy',
            ],
            'sections' => ['details' => 'Additional details'],
            'default_section' => 'details',
            'guard' => [
                ['method' => 'POST', 'uri' => 'api/department-policies', 'surface' => 'create', 'id_from' => 'data.id'],
                ['method' => 'PUT', 'uri' => 'api/department-policies/{id}', 'surface' => 'edit'],
            ],
            'built_in' => [
                ['label' => 'Policy Name', 'section' => 'details'],
                ['label' => 'Policy Code', 'section' => 'details'],
                ['label' => 'Status', 'section' => 'details'],
                ['label' => 'Description', 'section' => 'details'],
            ],
        ],

        // Organisation > Department Management: the existing Rules tab form.
        'department_rules' => [
            'label' => 'Department rule',
            'plural' => 'Department rules',
            'module' => 'organization',
            'module_label' => 'Organizational Management',
            'sub_module' => 'Organization Setup > Department Management',
            'table' => 'department_rules',
            'id_column' => 'id',
            'org_column' => 'sub_institute_id',
            'deleted_column' => 'deleted_at',
            'exclude_when_set' => null,
            'policy' => [
                'type' => 'role_set',
                'view' => ['administrator', 'hr_manager', 'hr_executive'],
                'edit' => ['administrator', 'hr_manager', 'hr_executive'],
            ],
            'surfaces' => [
                'create' => 'Add rule',
                'edit' => 'Edit rule',
            ],
            'sections' => ['details' => 'Additional details'],
            'default_section' => 'details',
            'guard' => [
                ['method' => 'POST', 'uri' => 'api/department-rules', 'surface' => 'create', 'id_from' => 'data.id'],
                ['method' => 'PUT', 'uri' => 'api/department-rules/{id}', 'surface' => 'edit'],
            ],
            'built_in' => [
                ['label' => 'Rule Name', 'section' => 'details'],
                ['label' => 'Rule Code', 'section' => 'details'],
                ['label' => 'Category', 'section' => 'details'],
                ['label' => 'Status', 'section' => 'details'],
                ['label' => 'Rule Logic', 'section' => 'details'],
            ],
        ],

        // Organisation > Department Management: the existing SOP upload/edit forms.
        'department_sops' => [
            'label' => 'Department SOP',
            'plural' => 'Department SOPs',
            'module' => 'organization',
            'module_label' => 'Organizational Management',
            'sub_module' => 'Organization Setup > Department Management',
            'table' => 'department_sops',
            'id_column' => 'id',
            'org_column' => 'sub_institute_id',
            'deleted_column' => 'deleted_at',
            'exclude_when_set' => null,
            'policy' => [
                'type' => 'role_set',
                'view' => ['administrator', 'hr_manager', 'hr_executive'],
                'edit' => ['administrator', 'hr_manager', 'hr_executive'],
            ],
            'surfaces' => [
                'create' => 'Upload SOP',
                'edit' => 'Edit SOP',
            ],
            'sections' => ['details' => 'Additional details'],
            'default_section' => 'details',
            'guard' => [
                ['method' => 'POST', 'uri' => 'api/department-sops', 'surface' => 'create', 'id_from' => 'data.id'],
                ['method' => 'POST', 'uri' => 'api/department-sops/{id}', 'surface' => 'edit'],
                ['method' => 'PUT', 'uri' => 'api/department-sops/{id}', 'surface' => 'edit'],
            ],
            'built_in' => [
                ['label' => 'Document Title', 'section' => 'details'],
                ['label' => 'Code', 'section' => 'details'],
                ['label' => 'Description', 'section' => 'details'],
                ['label' => 'Category', 'section' => 'details'],
                ['label' => 'Version', 'section' => 'details'],
                ['label' => 'Status', 'section' => 'details'],
                ['label' => 'Effective Date', 'section' => 'details'],
                ['label' => 'Review Date', 'section' => 'details'],
            ],
        ],

        // Organisation > My Department Documents: folder creation and the
        // existing folder write routes use DocumentAccess as their ACL.
        'document_folders' => [
            'label' => 'Document folder',
            'plural' => 'Document folders',
            'module' => 'organization',
            'module_label' => 'Organizational Management',
            'sub_module' => 'Organization Setup > My Department Documents',
            'table' => 'document_folders',
            'id_column' => 'id',
            'org_column' => 'sub_institute_id',
            'deleted_column' => 'deleted_at',
            'exclude_when_set' => null,
            'policy' => ['type' => 'document_folder'],
            'surfaces' => [
                'create' => 'New folder',
                'edit' => 'Edit folder',
            ],
            'sections' => ['details' => 'Folder details'],
            'default_section' => 'details',
            'guard' => [
                ['method' => 'POST', 'uri' => 'api/departments-management/{id}/documents/folders', 'surface' => 'create', 'id_from' => 'data.id'],
                ['method' => 'POST', 'uri' => 'api/documents/folders', 'surface' => 'create', 'id_from' => 'data.id'],
                ['method' => 'POST', 'uri' => 'api/documents/folders/{id}/duplicate', 'surface' => 'create', 'id_from' => 'data.folder_id'],
                ['method' => 'PATCH', 'uri' => 'api/documents/folders/{id}', 'surface' => 'edit'],
                ['method' => 'POST', 'uri' => 'api/documents/folders/{id}/move', 'surface' => 'edit'],
            ],
            'built_in' => [
                ['label' => 'Folder name', 'section' => 'details'],
                ['label' => 'Visibility', 'section' => 'details'],
                ['label' => 'Parent folder', 'section' => 'details'],
            ],
        ],

        'hrms_emp_leaves' => [
            'label' => 'Leave request',
            'plural' => 'Leave requests',
            'module' => 'hrms',
            'module_label' => 'HRIT Management',
            'sub_module' => 'Leave management > Leave Requests',
            'table' => 'hrms_emp_leaves',
            'id_column' => 'id',
            'org_column' => 'sub_institute_id',
            'deleted_column' => 'deleted_at',
            'exclude_when_set' => null,
            // Who may see or change a leave request is decided by the leave role matrix (`hrms_leave_role_permissions`: scope and approve_leave), not by a role list.
            'policy' => ['type' => 'leave'],
            'surfaces' => [
                'create' => 'Apply for leave',
                'edit' => 'Review leave request',
                'detail' => 'Leave request details',
            ],
            'sections' => ['details' => 'Additional details'],
            'default_section' => 'details',
            // Only a create: a leave request is not edited after it is made (an approver decides on it), so there is no update route. The applicant fills the fields; the guard lets the person who
            // just made the request save them without the right to approve it (`ValueStore::persistForRecord`, `$created`).
            'guard' => [
                ['method' => 'POST', 'uri' => 'api/leave/requests', 'surface' => 'create', 'id_from' => 'data.id'],
            ],
            'built_in' => [],
        ],

        // ── Sales & Marketing Intelligence ─────────────────────────────────────────────────────────────────────────────────────────────────────────────
        // The CRM tables carry only admin-ADDED fields on top of their fixed real columns. Rights are the CRM's own: the menu matrix row of the screen (`menuright` / `platformright`).
        // ── Talent > Development & Career Paths ───────────────────────────────────────────────────────────────────────────────────────────────
        'hrms_leave_types' => [
            'label' => 'Leave type',
            'plural' => 'Leave types',
            'module' => 'hrms',
            'module_label' => 'HRIT Management',
            'sub_module' => 'Leave management > Leave Configuration',
            'table' => 'hrms_leave_types',
            'id_column' => 'id',
            'org_column' => 'sub_institute_id',
            'deleted_column' => 'deleted_at',
            'exclude_when_set' => null,
            'policy' => [
                'type' => 'role_set',
                'view' => ['administrator', 'hr_manager', 'hr_executive'],
                'edit' => ['administrator', 'hr_manager', 'hr_executive'],
            ],
            'surfaces' => [
                'create' => 'Add leave type',
                'edit' => 'Edit leave type',
            ],
            'sections' => ['details' => 'Additional details'],
            'default_section' => 'details',
            'guard' => [
                ['method' => 'POST', 'uri' => 'api/leave/leave-types', 'surface' => 'create', 'id_from' => 'data.id'],
                ['method' => 'PATCH', 'uri' => 'api/leave/leave-types/{id}/status', 'surface' => 'edit'],
                ['method' => 'PUT', 'uri' => 'api/leave/leave-types/{id}', 'surface' => 'edit'],
            ],
            'built_in' => [
                ['label' => 'Leave Type Name', 'section' => 'details'],
                ['label' => 'Annual Quota', 'section' => 'details'],
                ['label' => 'Apply Quota To', 'section' => 'details'],
                ['label' => 'Carry Forward', 'section' => 'details'],
                ['label' => 'Status', 'section' => 'details'],
            ],
        ],

        // The Holiday calendar. The host's own gate is the leave role matrix (`configure_settings`, always true for an administrator); the role set is the same one Leave types uses.
        'hrms_holidays' => [
            'label' => 'Holiday',
            'plural' => 'Holidays',
            'module' => 'hrms',
            'module_label' => 'HRIT Management',
            'sub_module' => 'Leave management > Leave Configuration',
            'table' => 'hrms_holidays',
            'id_column' => 'id',
            'org_column' => 'sub_institute_id',
            'deleted_column' => 'deleted_at',
            'exclude_when_set' => null,
            'policy' => [
                'type' => 'role_set',
                'view' => ['administrator', 'hr_manager', 'hr_executive'],
                'edit' => ['administrator', 'hr_manager', 'hr_executive'],
            ],
            'surfaces' => [
                'create' => 'Add holiday',
                'edit' => 'Edit holiday',
            ],
            'sections' => ['details' => 'Additional details'],
            'default_section' => 'details',
            'guard' => [
                ['method' => 'POST', 'uri' => 'api/leave/holidays', 'surface' => 'create', 'id_from' => 'data.id'],
                ['method' => 'PUT', 'uri' => 'api/leave/holidays/{id}', 'surface' => 'edit'],
            ],
            'built_in' => [
                ['label' => 'Holiday Name', 'section' => 'details'],
                ['label' => 'Holiday Date', 'section' => 'details'],
                ['label' => 'Day Type', 'section' => 'details'],
                ['label' => 'Description', 'section' => 'details'],
            ],
        ],

        // Expense categories. The host's own gate is `profile:admin,hr` on the write routes (RoleKey::ALIASES: administrator, hr_manager, hr_executive), copied exactly.
        'hrms_expense_categories' => [
            'label' => 'Expense category',
            'plural' => 'Expense categories',
            'module' => 'hrms',
            'module_label' => 'HRIT Management',
            'sub_module' => 'Expense management > Expense Categories',
            'table' => 'hrms_expense_categories',
            'id_column' => 'id',
            'org_column' => 'sub_institute_id',
            'deleted_column' => 'deleted_at',
            'exclude_when_set' => null,
            'policy' => [
                'type' => 'role_set',
                'view' => ['administrator', 'hr_manager', 'hr_executive'],
                'edit' => ['administrator', 'hr_manager', 'hr_executive'],
            ],
            'surfaces' => [
                'create' => 'Add category',
                'edit' => 'Edit category',
            ],
            'sections' => ['details' => 'Additional details'],
            'default_section' => 'details',
            'guard' => [
                ['method' => 'POST', 'uri' => 'api/expenses/categories', 'surface' => 'create', 'id_from' => 'data.id'],
                ['method' => 'PUT', 'uri' => 'api/expenses/categories/{id}', 'surface' => 'edit'],
            ],
            'built_in' => [
                ['label' => 'Name', 'section' => 'details'],
                ['label' => 'Code', 'section' => 'details'],
                ['label' => 'Limit per expense', 'section' => 'details'],
                ['label' => 'Description', 'section' => 'details'],
                ['label' => 'Bill / receipt reference required', 'section' => 'details'],
                ['label' => 'Active', 'section' => 'details'],
            ],
        ],

        // Training sessions (Sessions & Calendar). The host's own gate is the controller's `admin`/`hr` profile check (administrator, hr_manager, hr_executive), copied exactly.
        'lms_virtual_classroom' => [
            'label' => 'Training session',
            'plural' => 'Training sessions',
            'module' => 'lms',
            'module_label' => 'Learning Management',
            'sub_module' => 'Sessions & Calendar',
            'table' => 'lms_virtual_classroom',
            'id_column' => 'id',
            'org_column' => 'sub_institute_id',
            'deleted_column' => 'deleted_at',
            'exclude_when_set' => null,
            'policy' => [
                'type' => 'role_set',
                'view' => ['administrator', 'hr_manager', 'hr_executive'],
                'edit' => ['administrator', 'hr_manager', 'hr_executive'],
            ],
            'surfaces' => [
                'create' => 'Schedule a session',
                'edit' => 'Edit session',
            ],
            'sections' => ['details' => 'Additional details'],
            'default_section' => 'details',
            'guard' => [
                ['method' => 'POST', 'uri' => 'api/lms/sessions', 'surface' => 'create', 'id_from' => 'data.id'],
                ['method' => 'PUT', 'uri' => 'api/lms/sessions/{id}', 'surface' => 'edit'],
            ],
            'built_in' => [
                ['label' => 'Session name', 'section' => 'details'],
                ['label' => 'Format', 'section' => 'details'],
                ['label' => 'Seats', 'section' => 'details'],
                ['label' => 'Part of course', 'section' => 'details'],
                ['label' => 'Date', 'section' => 'details'],
                ['label' => 'Start', 'section' => 'details'],
                ['label' => 'End', 'section' => 'details'],
                ['label' => 'Trainer', 'section' => 'details'],
                ['label' => 'Trainer email', 'section' => 'details'],
                ['label' => 'Join link', 'section' => 'details'],
                ['label' => 'Venue', 'section' => 'details'],
                ['label' => 'Description', 'section' => 'details'],
                ['label' => 'Joining notes', 'section' => 'details'],
            ],
        ],

        // The encrypted, one-row-per-provider tenant vault used by the delivery
        // settings (Organisation > Delivery). The Platform Services integration
        // credentials form that also wrote it was removed on 21 Dec 2026, so its
        // guard row went with it. Sender profiles are deliberately not listed here:
        // that screen owns smtp_details, not this vault table.
        'g2g_integration_credentials' => [
            'label' => 'Integration credential',
            'plural' => 'Integration credentials',
            'module' => 'organization',
            'module_label' => 'Organisation',
            'sub_module' => 'Organisation > Delivery and integrations',
            'table' => 'g2g_integration_credentials',
            'id_column' => 'id',
            'org_column' => 'sub_institute_id',
            'deleted_column' => null,
            'exclude_when_set' => null,
            'policy' => [
                'type' => 'role_set',
                'view' => ['administrator', 'hr_manager', 'hr_executive'],
                'edit' => ['administrator', 'hr_manager', 'hr_executive'],
            ],
            'surfaces' => [
                'create' => 'Configure integration',
                'edit' => 'Edit integration',
            ],
            'sections' => ['details' => 'Additional details'],
            'default_section' => 'details',
            'guard' => [
                ['method' => 'POST', 'uri' => 'api/organization/delivery/sms', 'surface' => 'create', 'id_from' => 'data.id'],
                ['method' => 'PUT', 'uri' => 'api/organization/delivery/sms/status', 'surface' => 'edit', 'id_from' => 'data.id'],
                ['method' => 'POST', 'uri' => 'api/organization/delivery/whatsapp', 'surface' => 'create', 'id_from' => 'data.id'],
                ['method' => 'PUT', 'uri' => 'api/organization/delivery/whatsapp/status', 'surface' => 'edit', 'id_from' => 'data.id'],
            ],
            'built_in' => [
                ['label' => 'Provider', 'section' => 'details'],
                ['label' => 'Status', 'section' => 'details'],
                ['label' => 'Credential settings', 'section' => 'details'],
            ],
        ],

        's_competency_career_paths' => [
            'label' => 'Career path',
            'plural' => 'Career paths',
            'module' => 'competency',
            'module_label' => 'Talent Management',
            'sub_module' => 'Development & Career Paths',
            'table' => 's_competency_career_paths',
            'id_column' => 'id',
            'org_column' => 'sub_institute_id',
            'deleted_column' => 'deleted_at',
            'exclude_when_set' => null,
            'policy' => [
                'type' => 'role_set',
                'view' => ['administrator', 'hr_manager', 'hr_executive'],
                'edit' => ['administrator', 'hr_manager', 'hr_executive'],
            ],
            'surfaces' => [
                'create' => 'Create career path',
                'edit' => 'Edit career path',
                'detail' => 'Career path details',
            ],
            'sections' => ['details' => 'Additional details'],
            'default_section' => 'details',
            'guard' => [
                ['method' => 'POST', 'uri' => 'api/competency/career-paths', 'surface' => 'create', 'id_from' => 'data.id'],
                ['method' => 'PUT', 'uri' => 'api/competency/career-paths/{id}', 'surface' => 'edit'],
            ],
            'built_in' => [
                ['label' => 'Path name', 'section' => 'details'],
                ['label' => 'Department', 'section' => 'details'],
                ['label' => 'Status', 'section' => 'details'],
                ['label' => 'Description', 'section' => 'details'],
                ['label' => 'Role steps', 'section' => 'details'],
            ],
        ],

        's_competency_certification_requirements' => [
            'label' => 'Certification requirement',
            'plural' => 'Certification requirements',
            'module' => 'competency',
            'module_label' => 'Talent Management',
            'sub_module' => 'Certifications',
            'table' => 's_competency_certification_requirements',
            'id_column' => 'id',
            'org_column' => 'sub_institute_id',
            'deleted_column' => 'deleted_at',
            'exclude_when_set' => null,
            'policy' => [
                'type' => 'role_set',
                'view' => ['administrator', 'hr_manager', 'hr_executive'],
                'edit' => ['administrator', 'hr_manager', 'hr_executive'],
            ],
            'surfaces' => [
                'create' => 'Add certification requirement',
                'edit' => 'Edit certification requirement',
                'detail' => 'Certification requirement details',
            ],
            'sections' => ['details' => 'Additional details'],
            'default_section' => 'details',
            'guard' => [
                ['method' => 'POST', 'uri' => 'api/competency/certification-requirements', 'surface' => 'create', 'id_from' => 'data.id'],
                ['method' => 'PUT', 'uri' => 'api/competency/certification-requirements/{id}', 'surface' => 'edit'],
            ],
            'built_in' => [
                ['label' => 'Certification name', 'section' => 'details'],
                ['label' => 'Type', 'section' => 'details'],
                ['label' => 'Issuing authority', 'section' => 'details'],
                ['label' => 'Job role', 'section' => 'details'],
                ['label' => 'Department', 'section' => 'details'],
                ['label' => 'Requirement', 'section' => 'details'],
                ['label' => 'Validity', 'section' => 'details'],
            ],
        ],

        'gtm_workflows' => [
            'label' => 'Workflow',
            'plural' => 'Workflows',
            'module' => 'crm',
            'module_label' => 'Sales & Marketing Intelligence',
            'sub_module' => 'Automations > Workflows',
            'table' => 'gtm_workflows',
            'id_column' => 'id',
            'org_column' => 'sub_institute_id',
            'deleted_column' => null,
            'exclude_when_set' => null,
            'policy' => [
                'type' => 'role_set',
                'view' => ['administrator', 'executive'],
                'edit' => ['administrator'],
            ],
            'surfaces' => [
                'create' => 'New automation',
                'edit' => 'Edit automation',
                'detail' => 'Workflow details',
            ],
            'sections' => ['details' => 'Additional details'],
            'default_section' => 'details',
            'guard' => [
                ['method' => 'POST', 'uri' => 'api/gtm/workflows', 'surface' => 'create', 'id_from' => 'data.workflow.id'],
                ['method' => 'PATCH', 'uri' => 'api/gtm/workflows/{id}', 'surface' => 'edit'],
            ],
            'built_in' => [
                ['label' => 'Name', 'section' => 'details'],
                ['label' => 'Description', 'section' => 'details'],
                ['label' => 'Trigger event', 'section' => 'details'],
                ['label' => 'Conditions', 'section' => 'details'],
                ['label' => 'Actions', 'section' => 'details'],
                ['label' => 'Approval setting', 'section' => 'details'],
                ['label' => 'Daily run limit', 'section' => 'details'],
            ],
        ],

        'gtm_outreach_messages' => [
            'label' => 'Outreach message',
            'plural' => 'Outreach messages',
            'module' => 'crm',
            'module_label' => 'Sales & Marketing Intelligence',
            'sub_module' => 'Agents > Outreach',
            'table' => 'gtm_outreach_messages',
            'id_column' => 'id',
            'org_column' => 'sub_institute_id',
            'deleted_column' => null,
            'exclude_when_set' => null,
            'policy' => [
                'type' => 'role_set',
                'view' => ['administrator', 'executive'],
                'edit' => ['administrator'],
            ],
            'surfaces' => [
                'create' => 'New outreach message',
                'edit' => 'Edit outreach message',
                'detail' => 'Outreach message details',
                'list' => 'Outreach message queue',
            ],
            'sections' => ['details' => 'Message details'],
            'default_section' => 'details',
            'guard' => [
                ['method' => 'POST', 'uri' => 'api/gtm/outreach', 'surface' => 'create', 'id_from' => 'data.message.id'],
                ['method' => 'POST', 'uri' => 'api/gtm/outreach/{id}/submit', 'surface' => 'edit'],
                ['method' => 'PATCH', 'uri' => 'api/gtm/outreach/{id}', 'surface' => 'edit'],
            ],
            'built_in' => [
                ['label' => 'Account', 'section' => 'details'],
                ['label' => 'Contact', 'section' => 'details'],
                ['label' => 'Subject', 'section' => 'details'],
                ['label' => 'Message', 'section' => 'details'],
            ],
        ],

        'gtm_segments' => [
            'label' => 'Segment',
            'plural' => 'Segments',
            'module' => 'crm',
            'module_label' => 'Sales & Marketing Intelligence',
            'sub_module' => 'Campaigns',
            'table' => 'gtm_segments',
            'id_column' => 'id',
            'org_column' => 'sub_institute_id',
            'deleted_column' => 'deleted_at',
            'exclude_when_set' => null,
            'policy' => [
                'type' => 'role_set',
                'view' => ['administrator', 'executive'],
                'edit' => ['administrator'],
            ],
            'surfaces' => [
                'create' => 'New segment',
                'edit' => 'Edit segment',
                'detail' => 'Segment details',
                'list' => 'Segment list',
            ],
            'sections' => ['details' => 'Segment details'],
            'default_section' => 'details',
            'guard' => [
                ['method' => 'POST', 'uri' => 'api/gtm/segments', 'surface' => 'create', 'id_from' => 'data.segment.id'],
                ['method' => 'PATCH', 'uri' => 'api/gtm/segments/{id}', 'surface' => 'edit'],
            ],
            'built_in' => [
                ['label' => 'Name', 'section' => 'details'],
                ['label' => 'Description', 'section' => 'details'],
                ['label' => 'Segment of', 'section' => 'details'],
                ['label' => 'Filters', 'section' => 'details'],
            ],
        ],

        'gtm_campaigns' => [
            'label' => 'Campaign',
            'plural' => 'Campaigns',
            'module' => 'crm',
            'module_label' => 'Sales & Marketing Intelligence',
            'sub_module' => 'Campaigns',
            'table' => 'gtm_campaigns',
            'id_column' => 'id',
            'org_column' => 'sub_institute_id',
            'deleted_column' => 'deleted_at',
            'exclude_when_set' => null,
            'policy' => [
                'type' => 'role_set',
                'view' => ['administrator', 'executive'],
                'edit' => ['administrator'],
            ],
            'surfaces' => [
                'create' => 'New campaign',
                'edit' => 'Edit campaign',
                'detail' => 'Campaign details',
                'list' => 'Campaign list',
            ],
            'sections' => ['details' => 'Campaign details'],
            'default_section' => 'details',
            'guard' => [
                ['method' => 'POST', 'uri' => 'api/gtm/campaigns', 'surface' => 'create', 'id_from' => 'data.campaign.id'],
                ['method' => 'POST', 'uri' => 'api/gtm/campaigns/{id}/members', 'surface' => 'edit'],
                ['method' => 'PATCH', 'uri' => 'api/gtm/campaigns/{id}', 'surface' => 'edit'],
            ],
            'built_in' => [
                ['label' => 'Name', 'section' => 'details'],
                ['label' => 'Kind', 'section' => 'details'],
                ['label' => 'Goal', 'section' => 'details'],
                ['label' => 'Industry pack', 'section' => 'details'],
                ['label' => 'Segment', 'section' => 'details'],
                ['label' => 'Owner', 'section' => 'details'],
                ['label' => 'Starts on', 'section' => 'details'],
                ['label' => 'Ends on', 'section' => 'details'],
            ],
        ],

        'gtm_renewals' => [
            'label' => 'Renewal',
            'plural' => 'Renewals',
            'module' => 'crm',
            'module_label' => 'Sales & Marketing Intelligence',
            'sub_module' => 'Customers',
            'table' => 'gtm_renewals',
            'id_column' => 'id',
            'org_column' => 'sub_institute_id',
            'deleted_column' => 'deleted_at',
            'exclude_when_set' => null,
            'policy' => [
                'type' => 'role_set',
                'view' => ['administrator', 'executive'],
                'edit' => ['administrator'],
            ],
            'surfaces' => [
                'create' => 'Record renewal',
                'edit' => 'Edit renewal',
                'detail' => 'Renewal details',
            ],
            'sections' => ['details' => 'Renewal details'],
            'default_section' => 'details',
            'guard' => [
                ['method' => 'POST', 'uri' => 'api/gtm/renewals', 'surface' => 'create', 'id_from' => 'data.renewal.id'],
                ['method' => 'PATCH', 'uri' => 'api/gtm/renewals/{id}', 'surface' => 'edit'],
            ],
            'built_in' => [
                ['label' => 'Customer account', 'section' => 'details'],
                ['label' => 'Renewal name', 'section' => 'details'],
                ['label' => 'Renewal date', 'section' => 'details'],
                ['label' => 'Amount', 'section' => 'details'],
                ['label' => 'Currency', 'section' => 'details'],
                ['label' => 'Owner', 'section' => 'details'],
            ],
        ],

        's_competency_frameworks' => [
            'label' => 'Competency framework',
            'plural' => 'Competency frameworks',
            'module' => 'competency',
            'module_label' => 'Capability Intelligence',
            'sub_module' => 'Capability Model > Frameworks & Requirements',
            'table' => 's_competency_frameworks',
            'id_column' => 'id',
            'org_column' => 'sub_institute_id',
            'deleted_column' => 'deleted_at',
            'exclude_when_set' => null,
            // The host's own gate is `capgate:/module/capability-intelligence/competency-framework@add|@edit`: the rights matrix on that screen (an administrator is always let in, which a record rule cannot say).
            'policy' => [
                'type' => 'menu_right',
                'links' => ['/module/capability-intelligence/competency-framework'],
            ],
            'surfaces' => [
                'create' => 'Create framework',
                'edit' => 'Edit framework',
                'detail' => 'Framework details',
            ],
            'sections' => ['details' => 'Additional details'],
            'default_section' => 'details',
            'guard' => [
                ['method' => 'POST', 'uri' => 'api/competency/frameworks', 'surface' => 'create', 'id_from' => 'data.id'],
                ['method' => 'PUT', 'uri' => 'api/competency/frameworks/{id}', 'surface' => 'edit'],
            ],
            'built_in' => [
                ['label' => 'Framework name', 'section' => 'details'],
                ['label' => 'Version', 'section' => 'details'],
                ['label' => 'Status', 'section' => 'details'],
                ['label' => 'Job role', 'section' => 'details'],
                ['label' => 'Description', 'section' => 'details'],
            ],
        ],

        's_competency_assessment_cycles' => [
            'label' => 'Review cycle',
            'plural' => 'Review cycles',
            'module' => 'competency',
            'module_label' => 'Capability Intelligence',
            'sub_module' => 'Assess & Review > Competency Assessments',
            'table' => 's_competency_assessment_cycles',
            'id_column' => 'id',
            'org_column' => 'sub_institute_id',
            'deleted_column' => 'deleted_at',
            'exclude_when_set' => null,
            // The host's own gate is `capgate:/module/lms/assessments@add|@edit`: the rights matrix on that screen (an administrator is always let in, which a record rule cannot say).
            'policy' => [
                'type' => 'menu_right',
                'links' => ['/module/lms/assessments'],
            ],
            'surfaces' => [
                'create' => 'New review cycle',
                'edit' => 'Edit review cycle',
                'detail' => 'Review cycle details',
            ],
            'sections' => ['details' => 'Additional details'],
            'default_section' => 'details',
            'guard' => [
                ['method' => 'POST', 'uri' => 'api/competency/assessment-cycles', 'surface' => 'create', 'id_from' => 'data.id'],
                ['method' => 'PUT', 'uri' => 'api/competency/assessment-cycles/{id}', 'surface' => 'edit'],
            ],
            'built_in' => [
                ['label' => 'Name', 'section' => 'details'],
                ['label' => 'Type', 'section' => 'details'],
                ['label' => 'Framework', 'section' => 'details'],
                ['label' => 'Start date', 'section' => 'details'],
                ['label' => 'End date', 'section' => 'details'],
            ],
        ],

        's_performance_goals' => [
            'label' => 'Performance goal',
            'plural' => 'Performance goals',
            'module' => 'talent',
            'module_label' => 'Talent Management',
            'sub_module' => 'Performance Reviews & Appraisals',
            'table' => 's_performance_goals',
            'id_column' => 'id',
            'org_column' => 'sub_institute_id',
            'deleted_column' => 'deleted_at',
            'exclude_when_set' => null,
            // The host's own gate is `subject:people_managers` (App\Support\SubjectAuthority::PEOPLE_MANAGERS) on the write routes.
            'policy' => [
                'type' => 'role_set',
                'view' => ['administrator', 'hr_manager', 'hr_executive', 'reporting_manager', 'department_head'],
                'edit' => ['administrator', 'hr_manager', 'hr_executive', 'reporting_manager', 'department_head'],
            ],
            'surfaces' => [
                'create' => 'Add goal',
                'edit' => 'Edit goal',
                'detail' => 'Goal details',
            ],
            'sections' => ['details' => 'Additional details'],
            'default_section' => 'details',
            'guard' => [
                ['method' => 'POST', 'uri' => 'api/performance/goals', 'surface' => 'create', 'id_from' => 'data.id'],
                ['method' => 'PUT', 'uri' => 'api/performance/goals/{id}', 'surface' => 'edit'],
            ],
            'built_in' => [
                ['label' => 'Employee', 'section' => 'details'],
                ['label' => 'Goal title', 'section' => 'details'],
                ['label' => 'Category', 'section' => 'details'],
                ['label' => 'Weightage %', 'section' => 'details'],
                ['label' => 'Metric', 'section' => 'details'],
                ['label' => 'Unit', 'section' => 'details'],
                ['label' => 'Target value', 'section' => 'details'],
                ['label' => 'Achieved value', 'section' => 'details'],
                ['label' => 'Start date', 'section' => 'details'],
                ['label' => 'Due date', 'section' => 'details'],
                ['label' => 'Progress %', 'section' => 'details'],
                ['label' => 'Status', 'section' => 'details'],
                ['label' => 'Description', 'section' => 'details'],
            ],
        ],

        's_performance_appraisals' => [
            'label' => 'Performance appraisal',
            'plural' => 'Performance appraisals',
            'module' => 'talent',
            'module_label' => 'Talent Management',
            'sub_module' => 'Performance Reviews & Appraisals',
            'table' => 's_performance_appraisals',
            'id_column' => 'id',
            'org_column' => 'sub_institute_id',
            'deleted_column' => 'deleted_at',
            'exclude_when_set' => null,
            // The host's own gate is `subject:record_owners` (App\Support\SubjectAuthority::RECORD_OWNERS) on the write routes.
            'policy' => [
                'type' => 'role_set',
                'view' => ['administrator', 'hr_manager', 'hr_executive'],
                'edit' => ['administrator', 'hr_manager', 'hr_executive'],
            ],
            'surfaces' => [
                'create' => 'New appraisal',
                'edit' => 'Edit appraisal',
                'detail' => 'Appraisal details',
            ],
            'sections' => ['details' => 'Additional details'],
            'default_section' => 'details',
            'guard' => [
                ['method' => 'POST', 'uri' => 'api/performance/appraisals', 'surface' => 'create', 'id_from' => 'data.id'],
                ['method' => 'PUT', 'uri' => 'api/performance/appraisals/{id}', 'surface' => 'edit'],
            ],
            'built_in' => [
                ['label' => 'Employee', 'section' => 'details'],
                ['label' => 'Final rating (0-5)', 'section' => 'details'],
                ['label' => 'Recommendation', 'section' => 'details'],
                ['label' => 'Current designation', 'section' => 'details'],
                ['label' => 'Proposed designation', 'section' => 'details'],
                ['label' => 'Current grade', 'section' => 'details'],
                ['label' => 'Proposed grade', 'section' => 'details'],
                ['label' => 'Effective date', 'section' => 'details'],
                ['label' => 'Status', 'section' => 'details'],
                ['label' => 'Remarks', 'section' => 'details'],
            ],
        ],

        'crm_leads' => [
            'label' => 'Lead', 'plural' => 'Leads', 'module' => 'crm', 'module_label' => 'Sales & Marketing Intelligence', 'sub_module' => 'Marketing > Leads',
            'table' => 'crm_leads', 'id_column' => 'id', 'org_column' => 'sub_institute_id', 'deleted_column' => 'deleted_at', 'exclude_when_set' => null,
            'policy' => ['type' => 'menu_right', 'menu_ids' => [201]],
            'surfaces' => ['create' => 'Add lead', 'edit' => 'Edit lead', 'detail' => 'Lead page'],
            'sections' => ['details' => 'Additional details'], 'default_section' => 'details', 'guard' => [
                ['method' => 'POST', 'uri' => 'api/crm/leads', 'surface' => 'create', 'id_from' => 'data.id'],
                ['method' => 'PUT', 'uri' => 'api/crm/leads/{id}', 'surface' => 'edit'],
            ], 'built_in' => [],
        ],
        'crm_contacts' => [
            'label' => 'Contact', 'plural' => 'Contacts', 'module' => 'crm', 'module_label' => 'Sales & Marketing Intelligence', 'sub_module' => 'Sales > Organizations',
            'table' => 'crm_contacts', 'id_column' => 'id', 'org_column' => 'sub_institute_id', 'deleted_column' => 'deleted_at', 'exclude_when_set' => null,
            'policy' => ['type' => 'menu_right', 'links' => ['/module/crm/marketing/contacts', '/module/crm/support/contacts']],
            'surfaces' => ['create' => 'Add contact', 'edit' => 'Edit contact', 'detail' => 'Contact page'],
            'sections' => ['details' => 'Additional details'], 'default_section' => 'details', 'guard' => [
                ['method' => 'POST', 'uri' => 'api/crm/contacts', 'surface' => 'create', 'id_from' => 'data.id'],
                ['method' => 'PUT', 'uri' => 'api/crm/contacts/{id}', 'surface' => 'edit'],
            ], 'built_in' => [],
        ],
        'crm_organizations' => [
            'label' => 'Organization', 'plural' => 'Organizations', 'module' => 'crm', 'module_label' => 'Sales & Marketing Intelligence', 'sub_module' => 'Sales > Organizations',
            'table' => 'crm_organizations', 'id_column' => 'id', 'org_column' => 'sub_institute_id', 'deleted_column' => 'deleted_at', 'exclude_when_set' => null,
            'policy' => ['type' => 'menu_right', 'links' => ['/module/crm/marketing/organizations', '/module/crm/support/organizations']],
            'surfaces' => ['create' => 'Add organization', 'edit' => 'Edit organization', 'detail' => 'Organization page'],
            'sections' => ['details' => 'Additional details'], 'default_section' => 'details', 'guard' => [
                ['method' => 'POST', 'uri' => 'api/crm/organizations', 'surface' => 'create', 'id_from' => 'data.id'],
                ['method' => 'PUT', 'uri' => 'api/crm/organizations/{id}', 'surface' => 'edit'],
            ], 'built_in' => [],
        ],
        'crm_campaigns' => [
            'label' => 'Campaign', 'plural' => 'Campaigns', 'module' => 'crm', 'module_label' => 'Sales & Marketing Intelligence', 'sub_module' => 'Marketing > Campaigns',
            'table' => 'crm_campaigns', 'id_column' => 'id', 'org_column' => 'sub_institute_id', 'deleted_column' => 'deleted_at', 'exclude_when_set' => null,
            'policy' => ['type' => 'menu_right', 'links' => ['/module/crm/marketing/campaigns']],
            'surfaces' => ['create' => 'Add campaign', 'edit' => 'Edit campaign', 'detail' => 'Campaign page'],
            'sections' => ['details' => 'Additional details'], 'default_section' => 'details', 'guard' => [
                ['method' => 'POST', 'uri' => 'api/crm/campaigns', 'surface' => 'create', 'id_from' => 'data.id'],
                ['method' => 'PUT', 'uri' => 'api/crm/campaigns/{id}', 'surface' => 'edit'],
            ], 'built_in' => [],
        ],
        'crm_opportunities' => [
            'label' => 'Opportunity', 'plural' => 'Opportunities', 'module' => 'crm', 'module_label' => 'Sales & Marketing Intelligence', 'sub_module' => 'Sales > Opportunities & Deals',
            'table' => 'crm_opportunities', 'id_column' => 'id', 'org_column' => 'sub_institute_id', 'deleted_column' => 'deleted_at', 'exclude_when_set' => null,
            'policy' => ['type' => 'menu_right', 'links' => ['/module/crm/sales/opportunities']],
            'surfaces' => ['create' => 'Add opportunity', 'edit' => 'Edit opportunity', 'detail' => 'Opportunity page'],
            'sections' => ['details' => 'Additional details'], 'default_section' => 'details', 'guard' => [
                ['method' => 'POST', 'uri' => 'api/crm/opportunities', 'surface' => 'create', 'id_from' => 'data.id'],
                ['method' => 'PUT', 'uri' => 'api/crm/opportunities/{id}', 'surface' => 'edit'],
            ], 'built_in' => [],
        ],
        'crm_quotes' => [
            'label' => 'Quote', 'plural' => 'Quotes', 'module' => 'crm', 'module_label' => 'Sales & Marketing Intelligence', 'sub_module' => 'Sales > Quotes',
            'table' => 'crm_quotes', 'id_column' => 'id', 'org_column' => 'sub_institute_id', 'deleted_column' => 'deleted_at', 'exclude_when_set' => null,
            'policy' => ['type' => 'menu_right', 'links' => ['/module/crm/sales/quotes']],
            'surfaces' => ['create' => 'Add quote', 'edit' => 'Edit quote', 'detail' => 'Quote page'],
            'sections' => ['details' => 'Additional details'], 'default_section' => 'details', 'guard' => [
                ['method' => 'POST', 'uri' => 'api/crm/quotes', 'surface' => 'create', 'id_from' => 'data.id'],
                ['method' => 'PUT', 'uri' => 'api/crm/quotes/{id}', 'surface' => 'edit'],
            ], 'built_in' => [],
        ],
        // Products and services share one table; the catalogue rights are two menu rows (CrmProductController::TYPE_LINKS).
        'crm_products' => [
            'label' => 'Product / Service', 'plural' => 'Products and services', 'module' => 'crm', 'module_label' => 'Sales & Marketing Intelligence', 'sub_module' => 'Sales > Products and Services',
            'table' => 'crm_products', 'id_column' => 'id', 'org_column' => 'sub_institute_id', 'deleted_column' => 'deleted_at', 'exclude_when_set' => null,
            'policy' => ['type' => 'menu_right', 'links' => ['/module/crm/sales/products', '/module/crm/sales/services']],
            'surfaces' => ['create' => 'Add product or service', 'edit' => 'Edit product or service', 'detail' => 'Product page'],
            'sections' => ['details' => 'Additional details'], 'default_section' => 'details', 'guard' => [], 'built_in' => [],
        ],
        'crm_sales_orders' => [
            'label' => 'Sales Order', 'plural' => 'Sales orders', 'module' => 'crm', 'module_label' => 'Sales & Marketing Intelligence', 'sub_module' => 'Sales > Sales Orders',
            'table' => 'crm_sales_orders', 'id_column' => 'id', 'org_column' => 'sub_institute_id', 'deleted_column' => 'deleted_at', 'exclude_when_set' => null,
            'policy' => ['type' => 'menu_right', 'links' => ['/module/crm/sales/sales-orders']],
            'surfaces' => ['create' => 'Add sales order', 'edit' => 'Edit sales order', 'detail' => 'Sales order page'],
            'sections' => ['details' => 'Additional details'], 'default_section' => 'details', 'guard' => [
                ['method' => 'POST', 'uri' => 'api/crm/sales-orders', 'surface' => 'create', 'id_from' => 'data.id'],
                ['method' => 'POST', 'uri' => 'api/crm/sales-orders/from-quote/{quoteId}', 'surface' => 'create', 'id_from' => 'data.id'],
                ['method' => 'PUT', 'uri' => 'api/crm/sales-orders/{id}', 'surface' => 'edit'],
            ], 'built_in' => [],
        ],
        'crm_invoices' => [
            'label' => 'Invoice', 'plural' => 'Invoices', 'module' => 'crm', 'module_label' => 'Sales & Marketing Intelligence', 'sub_module' => 'Sales > Invoices',
            'table' => 'crm_invoices', 'id_column' => 'id', 'org_column' => 'sub_institute_id', 'deleted_column' => 'deleted_at', 'exclude_when_set' => null,
            'policy' => ['type' => 'menu_right', 'links' => ['/module/crm/sales/invoices']],
            'surfaces' => ['create' => 'Add invoice', 'edit' => 'Edit invoice', 'detail' => 'Invoice page'],
            'sections' => ['details' => 'Additional details'], 'default_section' => 'details', 'guard' => [
                ['method' => 'POST', 'uri' => 'api/crm/invoices', 'surface' => 'create', 'id_from' => 'data.id'],
                ['method' => 'POST', 'uri' => 'api/crm/invoices/from-sales-order/{salesOrderId}', 'surface' => 'create', 'id_from' => 'data.id'],
                ['method' => 'PUT', 'uri' => 'api/crm/invoices/{id}', 'surface' => 'edit'],
            ], 'built_in' => [],
        ],
        'crm_tickets' => [
            'label' => 'Ticket', 'plural' => 'Tickets', 'module' => 'crm', 'module_label' => 'Support', 'sub_module' => 'Tickets',
            'table' => 'crm_tickets', 'id_column' => 'id', 'org_column' => 'sub_institute_id', 'deleted_column' => 'deleted_at', 'exclude_when_set' => null,
            'policy' => ['type' => 'menu_right', 'links' => ['/module/crm/support/tickets']],
            'surfaces' => ['create' => 'Add ticket', 'edit' => 'Edit ticket', 'detail' => 'Ticket page'],
            'sections' => ['details' => 'Additional details'], 'default_section' => 'details', 'guard' => [
                ['method' => 'POST', 'uri' => 'api/crm/tickets', 'surface' => 'create', 'id_from' => 'data.id'],
                ['method' => 'PUT', 'uri' => 'api/crm/tickets/{id}', 'surface' => 'edit'],
            ], 'built_in' => [],
        ],
        'crm_faqs' => [
            'label' => 'FAQ', 'plural' => 'FAQs', 'module' => 'crm', 'module_label' => 'Support', 'sub_module' => 'FAQ',
            'table' => 'crm_faqs', 'id_column' => 'id', 'org_column' => 'sub_institute_id', 'deleted_column' => 'deleted_at', 'exclude_when_set' => null,
            'policy' => ['type' => 'menu_right', 'links' => ['/module/crm/support/faq']],
            'surfaces' => ['create' => 'Add FAQ', 'edit' => 'Edit FAQ', 'detail' => 'FAQ page'],
            'sections' => ['details' => 'Additional details'], 'default_section' => 'details', 'guard' => [
                ['method' => 'POST', 'uri' => 'api/crm/faqs', 'surface' => 'create', 'id_from' => 'data.id'],
                ['method' => 'PUT', 'uri' => 'api/crm/faqs/{id}', 'surface' => 'edit'],
            ], 'built_in' => [],
        ],
        'crm_service_contracts' => [
            'label' => 'Service Contract', 'plural' => 'Service contracts', 'module' => 'crm', 'module_label' => 'Support', 'sub_module' => 'Service Contracts',
            'table' => 'crm_service_contracts', 'id_column' => 'id', 'org_column' => 'sub_institute_id', 'deleted_column' => 'deleted_at', 'exclude_when_set' => null,
            'policy' => ['type' => 'menu_right', 'links' => ['/module/crm/support/service-contracts']],
            'surfaces' => ['create' => 'Add service contract', 'edit' => 'Edit service contract', 'detail' => 'Service contract page'],
            'sections' => ['details' => 'Additional details'], 'default_section' => 'details', 'guard' => [
                ['method' => 'POST', 'uri' => 'api/crm/service-contracts', 'surface' => 'create', 'id_from' => 'data.id'],
                ['method' => 'PUT', 'uri' => 'api/crm/service-contracts/{id}', 'surface' => 'edit'],
            ], 'built_in' => [],
        ],
        'crm_assets' => [
            'label' => 'Asset', 'plural' => 'Assets', 'module' => 'crm', 'module_label' => 'Support', 'sub_module' => 'Assets',
            'table' => 'crm_assets', 'id_column' => 'id', 'org_column' => 'sub_institute_id', 'deleted_column' => 'deleted_at', 'exclude_when_set' => null,
            'policy' => ['type' => 'menu_right', 'links' => ['/module/crm/support/assets']],
            'surfaces' => ['create' => 'Add asset', 'edit' => 'Edit asset', 'detail' => 'Asset page'],
            'sections' => ['details' => 'Additional details'], 'default_section' => 'details', 'guard' => [
                ['method' => 'POST', 'uri' => 'api/crm/assets', 'surface' => 'create', 'id_from' => 'data.id'],
                ['method' => 'PUT', 'uri' => 'api/crm/assets/{id}', 'surface' => 'edit'],
            ], 'built_in' => [],
        ],
        // Email templates (Support > Email Templates). The host's own gate is `platformright:/module/crm/support/email-templates,add` on create and `,edit` on update; the same screen row is the rule here.
        'crm_email_templates' => [
            'label' => 'Email Template', 'plural' => 'Email templates', 'module' => 'crm', 'module_label' => 'Support', 'sub_module' => 'Email Templates',
            'table' => 'crm_email_templates', 'id_column' => 'id', 'org_column' => 'sub_institute_id', 'deleted_column' => 'deleted_at', 'exclude_when_set' => null,
            'policy' => ['type' => 'menu_right', 'links' => ['/module/crm/support/email-templates']],
            'surfaces' => ['create' => 'Add email template', 'edit' => 'Edit email template', 'detail' => 'Email template page'],
            'sections' => ['details' => 'Additional details'], 'default_section' => 'details', 'guard' => [
                ['method' => 'POST', 'uri' => 'api/crm/email-templates', 'surface' => 'create', 'id_from' => 'data.id'],
                ['method' => 'PUT', 'uri' => 'api/crm/email-templates/{id}', 'surface' => 'edit'],
            ], 'built_in' => [
                ['label' => 'Name', 'section' => 'details'],
                ['label' => 'Folder', 'section' => 'details'],
                ['label' => 'Subject', 'section' => 'details'],
                ['label' => 'Body', 'section' => 'details'],
                ['label' => 'Assigned To', 'section' => 'details'],
            ],
        ],
        // ── Task Management > Backlog ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────
        // The host's own gate on the two write routes is `task.permission:task.create`, which is NOT one of the privileged abilities: any signed-in person passes it, and reads are open to the
        // organisation. So every role the platform defines may see and change the answers (RoleKey::ALL); a person whose role cannot be resolved is not in the list, which is narrower than the host.
        'task_management_backlog_items' => [
            'label' => 'Backlog item',
            'plural' => 'Backlog items',
            'module' => 'task',
            'module_label' => 'Task Management',
            'sub_module' => 'Backlog',
            'table' => 'task_management_backlog_items',
            'id_column' => 'id',
            'org_column' => 'sub_institute_id',
            'deleted_column' => 'deleted_at',
            'exclude_when_set' => null,
            'policy' => [
                'type' => 'role_set',
                'view' => ['employee', 'reporting_manager', 'department_head', 'hr_executive', 'hr_manager', 'administrator', 'executive', 'auditor', 'recruiter'],
                'edit' => ['employee', 'reporting_manager', 'department_head', 'hr_executive', 'hr_manager', 'administrator', 'executive', 'auditor', 'recruiter'],
            ],
            'surfaces' => [
                'create' => 'Add to backlog',
                'edit' => 'Edit backlog item',
            ],
            'sections' => ['details' => 'Additional details'],
            'default_section' => 'details',
            'guard' => [
                ['method' => 'POST', 'uri' => 'api/task-management/backlog', 'surface' => 'create', 'id_from' => 'data.id'],
                ['method' => 'PUT', 'uri' => 'api/task-management/backlog/{id}', 'surface' => 'edit'],
            ],
            'built_in' => [
                ['label' => 'What needs doing', 'section' => 'details'],
                ['label' => 'Notes', 'section' => 'details'],
                ['label' => 'Type', 'section' => 'details'],
                ['label' => 'Priority', 'section' => 'details'],
                ['label' => 'Workstream', 'section' => 'details'],
            ],
        ],
        // ── Talent > Administration ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────
        // The hiring team roster (Administration > Permissions). The host routes are `profile:admin,hr` for writes and `profile:admin,hr,recruiter` for the roster, so a recruiter sees
        // the answers and cannot change them. The roster has an Add dialog and an Activate/Deactivate button (a PUT of `active`); it has no edit form of its own.
        'talent_team_members' => [
            'label' => 'Hiring team member',
            'plural' => 'Hiring team members',
            'module' => 'talent',
            'module_label' => 'Talent Management',
            'sub_module' => 'Administration',
            'table' => 'talent_team_members',
            'id_column' => 'id',
            'org_column' => 'sub_institute_id',
            'deleted_column' => 'deleted_at',
            'exclude_when_set' => null,
            'policy' => [
                'type' => 'role_set',
                'view' => ['administrator', 'hr_manager', 'hr_executive', 'recruiter'],
                'edit' => ['administrator', 'hr_manager', 'hr_executive'],
            ],
            'surfaces' => [
                'create' => 'Add to the hiring team',
                'edit' => 'Edit hiring team member',
            ],
            'sections' => ['details' => 'Additional details'],
            'default_section' => 'details',
            'guard' => [
                ['method' => 'POST', 'uri' => 'api/talent/hiring-team', 'surface' => 'create', 'id_from' => 'data.id'],
                ['method' => 'PUT', 'uri' => 'api/talent/hiring-team/{id}', 'surface' => 'edit'],
            ],
            // Read from components/domain/talent/administration/hiring-team-panel.tsx (AddMemberDialog), 21 Dec 2026.
            'built_in' => [
                ['label' => 'Employee', 'section' => 'details'],
                ['label' => 'Role', 'section' => 'details'],
                ['label' => 'Department', 'section' => 'details'],
            ],
        ],

        // ── Talent > Recruitment ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────
        // Interview schedules: the Schedule interview / Reschedule interview drawer. The host is Route::resource('interview-schedules', ...) behind `profile:admin,hr,recruiter`, so the same
        // people read and write. The resource's record parameter is `interview_schedule` (not `id`), and its edit is PUT or PATCH; the legacy `PUT api/interview-schedules` (customUpdate,
        // id in the body) has no screen that calls it and is left unguarded. Registered on 24 Dec 2026 (finish run, D15): the entry was written on 21 Dec (S12 batch, parked in
        // `_evidence/s12-batch/parked/`) and held back until the drawer that draws the questions was committed. The cancel (`POST api/interview-schedules/{id}/cancel`) saves no field, so it is not guarded.
        'talent_interview_schedules' => [
            'label' => 'Interview schedule',
            'plural' => 'Interview schedules',
            'module' => 'talent',
            'module_label' => 'Talent Management',
            'sub_module' => 'Recruitment',
            'table' => 'talent_interview_schedules',
            'id_column' => 'id',
            'org_column' => 'sub_institute_id',
            'deleted_column' => 'deleted_at',
            'exclude_when_set' => null,
            // Route::resource('interview-schedules', ...)->middleware('profile:admin,hr,recruiter'): the same people read and write.
            'policy' => [
                'type' => 'role_set',
                'view' => ['administrator', 'hr_manager', 'hr_executive', 'recruiter'],
                'edit' => ['administrator', 'hr_manager', 'hr_executive', 'recruiter'],
            ],
            'surfaces' => [
                'create' => 'Schedule interview',
                'edit' => 'Reschedule interview',
            ],
            'sections' => ['details' => 'Additional details'],
            'default_section' => 'details',
            'guard' => [
                ['method' => 'POST', 'uri' => 'api/interview-schedules', 'surface' => 'create', 'id_from' => 'data.id'],
                ['method' => 'PUT', 'uri' => 'api/interview-schedules/{interview_schedule}', 'surface' => 'edit', 'id_param' => 'interview_schedule'],
                ['method' => 'PATCH', 'uri' => 'api/interview-schedules/{interview_schedule}', 'surface' => 'edit', 'id_param' => 'interview_schedule'],
            ],
            // Read from components/domain/talent/recruitment/recruitment-action-drawer.tsx (the interview branch; its boxes carry placeholders, not labels), 21 Dec 2026.
            'built_in' => [
                ['label' => 'Job', 'section' => 'details'],
                ['label' => 'Candidate', 'section' => 'details'],
                ['label' => 'Date', 'section' => 'details'],
                ['label' => 'Time', 'section' => 'details'],
                ['label' => 'Duration (minutes)', 'section' => 'details'],
                ['label' => 'Location or meeting link', 'section' => 'details'],
                ['label' => 'Panel', 'section' => 'details'],
                ['label' => 'Notes', 'section' => 'details'],
            ],
        ],
    ],

    /*
    | Limits (decision D8, 15 Dec 2026): one screen stays light, and a choice list stays something a person can read.
    */
    'limits' => [
        'fields_per_entity' => 40,
        'choices_per_field' => 50,
        'label' => 50,
        'help' => 255,
        'choice_label' => 50,
        'choice_value' => 50,
    ],

    /*
    | The two rights that decide who may OPEN Field settings and who may CHANGE it. Written ONCE: `routes/fields.php` builds its gate from this, and the rights check reads it back from the
    | route being served. The first row is the hidden menu row `2027_01_16_094000_add_field_settings_menu_row` creates; the second is the Platform Services module row the old screen was
    | gated by (so an administrator who could open the old page can still open the new one).
    */
    'rights' => [
        'link' => '/platform-services/fields-configuration',
        'module_template' => '/platform-services/workflow?module={module}',
    ],
];
