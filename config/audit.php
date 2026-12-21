<?php

/**
 * THE AUDIT LOG (Platform Services). One place for every tunable of the audit system.
 *
 * Design and the reasons: docs/platform-services/audit-log/CONTRACT.md. The event store (`g2g_event`) is the record; this file only says how it is read, labelled
 * and protected. Plain arrays only (no closures), so `php artisan config:cache` works.
 */
return [
    /** The zone people read times in (the application stores UTC). The filter dates "from" and "to" are days in THIS zone. */
    'display_timezone' => env('AUDIT_DISPLAY_TZ', 'Asia/Kolkata'),

    'page_size' => 50,
    'max_page_size' => 100,

    /** The most rows one export may contain. Exporting is itself an audit event. */
    'export_max_rows' => 10000,

    /** Search the names with an InnoDB FULLTEXT index when the host has it (MariaDB only); otherwise, and for words shorter than 3 letters, LIKE. */
    'fulltext' => (bool) env('AUDIT_FULLTEXT', true),

    /**
     * Modules as a person knows them: key => the name on the screen. An event stores the KEY. The names follow the menu.
     */
    'modules' => [
        'auth' => 'Sign-in and security',
        'rbac' => 'Roles and Permissions',
        'audit' => 'Audit Log',
        'platform' => 'Platform Services',
        'organization' => 'Organisation',
        'hrms' => 'HR',
        'talent' => 'Talent Management',
        'lms' => 'Learning (LMS)',
        'competency' => 'Capability Intelligence',
        'task' => 'Task Management',
        'crm' => 'CRM',
        'documents' => 'Documents',
        'leave' => 'Leave',
        'attendance' => 'Attendance',
        'payroll' => 'Payroll',
        'performance' => 'Performance',
        'onboarding' => 'Onboarding',
        'recruitment' => 'Recruitment',
        'import' => 'Imports and exports',
        'getting_started' => 'Getting started',
    ],

    /**
     * Events written by code that does not know the audit system yet carry only a type like `leave.decided`. The first word of the type names the module,
     * unless it is listed here. (An unlisted first word is used as it is, humanised.)
     */
    'prefix_module' => [
        'rights' => 'rbac', 'role' => 'rbac', 'profile' => 'rbac',
        'auth' => 'auth', 'access' => 'auth', 'login' => 'auth',
        'audit' => 'audit',
        'employee' => 'hrms', 'user' => 'hrms', 'hrms' => 'hrms',
        'leave' => 'leave', 'attendance' => 'attendance', 'payroll' => 'payroll',
        'capability' => 'competency', 'competency' => 'competency', 'assessment' => 'competency', 'development' => 'competency',
        'course' => 'lms', 'enrolment' => 'lms', 'lms' => 'lms', 'certificate' => 'lms',
        'task' => 'task',
        'crm' => 'crm', 'gtm' => 'crm', 'lead' => 'crm', 'signal' => 'crm', 'opportunity' => 'crm', 'product' => 'crm',
        'automation' => 'platform', 'workflow' => 'platform', 'schedule' => 'platform', 'platform' => 'platform', 'agent' => 'platform',
        'document' => 'documents',
        'performance' => 'performance', 'onboarding' => 'onboarding', 'recruitment' => 'recruitment',
        'import' => 'import', 'export' => 'import',
    ],

    /**
     * Event types (shell patterns) whose audit row is part of the action: if it cannot be written the action does not happen (fail closed).
     * Every other type fails OPEN: a failed write is logged, counted, spooled to a file, and the business action goes on.
     */
    'fail_closed' => ['rights.*', 'role.*', 'user.created', 'user.deleted', 'user.role_changed', 'employee.role_changed'],

    /**
     * What may be written about a field, decided by its name (a catalogue entry may override per field).
     *   never_store   the value is never stored, only the fact that it changed: secrets
     *   changed_only  same handling, but the person is shown "changed (value hidden)": pay, bank, government ids
     *   masked        a partly hidden value is shown (a***@x.com, ******1234); the real one is not stored
     * Anything else is stored in full.
     */
    'classify' => [
        'never_store' => ['password', 'passwd', 'pwd', 'secret', 'token', 'otp', 'api_key', 'apikey', 'private_key', 'credential', 'remember'],
        'changed_only' => ['salary', 'ctc', 'basic_pay', 'gross', 'net_pay', 'bank_account', 'account_number', 'account_no', 'ifsc', 'pan_no', 'pan_number', 'aadhaar', 'aadhar', 'passport', 'tax_id', 'ssn'],
        'masked_email' => ['email'],
        'masked_phone' => ['mobile', 'phone', 'contact_no'],
    ],

    /**
     * How a stored id becomes a name at the moment an event is written. `label` is one column or several (joined with a space); `fallback` is tried when they are empty.
     * Add a row here (or in a catalogue entry) and every event that names that reference becomes readable; nothing else changes.
     */
    'references' => [
        'user' => ['table' => 'tbluser', 'id' => 'id', 'label' => ['first_name', 'last_name'], 'fallback' => 'user_name'],
        'role' => ['table' => 'tbluserprofilemaster', 'id' => 'id', 'label' => 'name', 'tenant' => 'sub_institute_id'],
        'menu' => ['table' => 'tblmenumaster_g2g', 'id' => 'id', 'label' => 'menu_name'],
        'organisation' => ['table' => 'school_setup', 'id' => 'id', 'label' => 'SchoolName'],
        // `tenant` = the column that holds the organisation: a lookup is then limited to the event's own organisation, so an id that points at another organisation's record
        // can never put that organisation's name into this one's log. (`user` has none: a group administrator's home account belongs to the group.)
        'department' => ['table' => 'hrms_departments', 'id' => 'id', 'label' => 'department', 'tenant' => 'sub_institute_id'],
        'center' => ['table' => 'org_locations', 'id' => 'id', 'label' => 'name', 'tenant' => 'sub_institute_id'],
        'jobrole' => ['table' => 's_user_jobrole', 'id' => 'id', 'label' => 'jobrole', 'tenant' => 'sub_institute_id'],
        'lead' => ['table' => 'crm_leads', 'id' => 'id', 'label' => ['first_name', 'last_name'], 'fallback' => 'company', 'tenant' => 'sub_institute_id'],
        'opportunity' => ['table' => 'crm_opportunities', 'id' => 'id', 'label' => 'name', 'tenant' => 'sub_institute_id'],
        'quote' => ['table' => 'crm_quotes', 'id' => 'id', 'label' => 'subject', 'tenant' => 'sub_institute_id'],
        'invoice' => ['table' => 'crm_invoices', 'id' => 'id', 'label' => 'subject', 'tenant' => 'sub_institute_id'],
        'sales_order' => ['table' => 'crm_sales_orders', 'id' => 'id', 'label' => 'subject', 'tenant' => 'sub_institute_id'],
        'account' => ['table' => 'gtm_accounts', 'id' => 'id', 'label' => 'name', 'tenant' => 'sub_institute_id'],
        'deal' => ['table' => 'gtm_deals', 'id' => 'id', 'label' => 'name', 'tenant' => 'sub_institute_id'],
        'contact' => ['table' => 'gtm_contacts', 'id' => 'id', 'label' => 'full_name', 'tenant' => 'sub_institute_id'],
        'workflow' => ['table' => 'gtm_workflows', 'id' => 'id', 'label' => 'name', 'tenant' => 'sub_institute_id'],
        'campaign' => ['table' => 'gtm_campaigns', 'id' => 'id', 'label' => 'name', 'tenant' => 'sub_institute_id'],
        'outreach' => ['table' => 'gtm_outreach_messages', 'id' => 'id', 'label' => 'subject', 'tenant' => 'sub_institute_id'],
        'automation' => ['table' => 'g2g_automation', 'id' => 'id', 'label' => 'name', 'tenant' => 'sub_institute_id'],
    ],

    /** entity_type of an event => the reference that names the record it is about (for events whose writer did not say). */
    'entity_refs' => [
        'user' => 'user', 'tbluser' => 'user', 'employee' => 'user',
        'role' => 'role', 'profile' => 'role', 'tbluserprofilemaster' => 'role',
        'menu' => 'menu', 'tblmenumaster_g2g' => 'menu',
        'organisation' => 'organisation', 'school_setup' => 'organisation',
        'department' => 'department', 'hrms_departments' => 'department',
        'crm_leads' => 'lead', 'crm_opportunities' => 'opportunity', 'crm_quotes' => 'quote', 'crm_invoices' => 'invoice', 'crm_sales_orders' => 'sales_order',
        'gtm_accounts' => 'account', 'gtm_deals' => 'deal', 'gtm_contacts' => 'contact', 'gtm_workflows' => 'workflow', 'gtm_campaigns' => 'campaign',
        'gtm_outreach_messages' => 'outreach',
        'automation' => 'automation', 'g2g_automation' => 'automation',
    ],

    /** Entity types that ARE a person: the id is also the "person this is about". */
    'person_entities' => ['user', 'tbluser', 'employee'],

    /**
     * THE COVERAGE FLOOR (app/Domain/Audit/Floor/ChangeFloor.php). A module that has not joined the audit log yet still leaves one line per successful change request:
     * who, which module, which action, which record. It is an `activity`-tier event of type `http.change` with `data_quality = partial` (no values). It writes ONLY when
     * the request wrote no event of its own, never blocks or fails a request, and runs after the response is sent.
     *   mode   'on' | 'off'  (AUDIT_FLOOR=off switches it off without a deploy)
     *   modules  controller class contains the key => module key (first match wins); no match => the first path segment after `api/`
     *   skip_paths  route patterns that are not a change by a person (sign-in and the like have their own events; read-by-POST screens)
     *   read_verbs  an action whose name starts with one of these only reads, whatever the HTTP verb
     */
    'floor' => [
        // Off while the test suite runs (APP_ENV=testing): dozens of older tests count `g2g_event` rows exactly after an HTTP call. The floor's own test switches it on.
        'mode' => env('AUDIT_FLOOR', env('APP_ENV') === 'testing' ? 'off' : 'on'),
        'modules' => [
            'Api\\Crm' => 'crm', 'Api\\Gtm' => 'crm', 'Api\\Signals' => 'crm', 'Api\\ProductMaster' => 'crm', 'Api\\OrgAccounts' => 'crm', 'Api\\Agentic' => 'crm', 'Api\\Agent\\' => 'crm',
            'Api\\Competency' => 'competency', 'Api\\TaskManagement' => 'task', 'Api\\Performance' => 'performance', 'Api\\Onboarding' => 'onboarding',
            'Api\\Leave' => 'leave', 'Api\\Attendance' => 'attendance', 'Payroll' => 'payroll', 'Controllers\\HRMS' => 'hrms',
            'Api\\Talent' => 'talent', 'Controllers\\talent' => 'talent', 'Api\\Offboarding' => 'talent', 'Api\\Mobility' => 'talent', 'Api\\Portfolio' => 'talent',
            'Api\\Organization' => 'organization', 'Controllers\\settings' => 'organization', 'Controllers\\school_setup' => 'organization',
            'Api\\Account' => 'auth', 'Controllers\\auth' => 'auth',
            'Controllers\\lms' => 'lms', 'Lms' => 'lms', 'Documents' => 'documents', 'Idms' => 'documents',
            'Import' => 'import', 'Controllers\\Platform' => 'platform', 'Controllers\\AI' => 'platform',
        ],
        'skip_paths' => [
            'api/audit/*', 'api/login', 'api/logout', 'api/*/login', 'api/*/logout', 'api/auth/*', '*otp*', '*password*', '*two-factor*', '*2fa*', '*/token*', '*refresh-token*',
            '*heartbeat*', '*telemetry*', '*analytics*', '*/track*', '*search*', '*autocomplete*', '*preview*', '*export*', '*download*', '*dry-run*', '*validate*',
        ],
        'read_verbs' => ['get', 'list', 'index', 'show', 'search', 'fetch', 'find', 'filter', 'preview', 'export', 'download', 'validate', 'query', 'lookup', 'suggest', 'autocomplete', 'calculate', 'compute', 'dry', 'ping', 'read', 'view', 'count', 'options', 'resolve', 'check', 'test', 'preview', 'simulate', 'drilldown'],
        // Any word of the action's name from this list makes it a read (a report, a print, a download), unless the name STARTS with a write verb (`confirmPreview` imports a file).
        'read_words' => ['report', 'print', 'pdf', 'excel', 'csv', 'download', 'export', 'preview'],
        'write_verbs' => ['store', 'create', 'add', 'save', 'update', 'edit', 'delete', 'destroy', 'remove', 'set', 'assign', 'approve', 'reject', 'submit', 'send', 'import', 'restore', 'regenerate', 'confirm', 'cancel', 'toggle', 'change', 'move', 'reorder', 'publish', 'archive', 'activate', 'deactivate', 'upload', 'sync', 'run', 'start', 'stop', 'mark', 'bulk'],
    ],

    /** Sealing and verification (docs/platform-services/audit-log/CONTRACT.md section 7). The key lives in the environment, never in the database. */
    'seal' => [
        'hmac_key' => env('AUDIT_HMAC_KEY'),
        'batch' => 1000,
    ],

    /** Where an event goes when the database refused it and the type fails open. `audit:spool-drain` puts them back. */
    'spool_path' => storage_path('app/audit-spool'),

    /**
     * Retention. null = never deleted by this system. NO deletion code ships: `audit:retention` only REPORTS what a period would cover.
     * A real archive or delete is an owner decision and would itself be written as an audit event first.
     */
    'retention_days' => ['security' => null, 'business' => null, 'activity' => 365],
];
