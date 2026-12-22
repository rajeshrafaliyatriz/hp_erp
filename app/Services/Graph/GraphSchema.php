<?php

namespace App\Services\Graph;

/**
 * The single source of truth for the SQL-to-Neo4j model documented in
 * `docs/knowledge-graph-architecture-and-model.md`. The outbox drain
 * pipeline, the backfill command, and the reconciliation tool all read this
 * one map instead of re-encoding the 48-table model three times.
 *
 * Column names here were verified directly against the live `hp_erp` schema
 * (`information_schema.columns`) on 2026-12-04, not transcribed from memory
 * of the architecture doc's prose.
 *
 * Two kinds of entries:
 *   - `nodes()`: one `:G2gNode` per row. `relationships` are COLUMN-DRIVEN,
 *     N:1 FK edges maintained BY the source node's own sync (doc §5.2) — the
 *     engine deletes the old edge of that type from this node and recreates
 *     it from the current FK value, so a changed FK doesn't leave a stale
 *     edge behind.
 *   - `edges()`: join/transaction tables where each ROW is one relationship
 *     instance (doc §5.1, N:M), stamped with `source_table`/`source_pk` on
 *     the relationship itself so a delete can target the exact edge a SQL
 *     row produced, not "the first matching edge".
 *
 * A handful of tables need resolution logic no declarative map can express
 * (dual-id-space lookups, a tenant resolved via a parent row) — those are
 * listed in `edges()` with `'resolver' => '<methodName>'` and implemented as
 * named methods on `G2gGraphProjector`, not forced into this data structure.
 */
class GraphSchema
{
    /**
     * Columns that must never be projected to Neo4j, defensively enforced by
     * NodeSchemaTest even though the property maps below are an explicit
     * allowlist (so a sensitive column can only leak by being added to a
     * `properties` map by name, which this constant exists to catch in
     * review/tests, not to filter at runtime).
     */
    public const SENSITIVE_COLUMNS = [
        'password', 'plain_password', 'otp', 'fcm_token', 'login_ip',
        'account_no', 'ifsc_code', 'pan_no', 'aadhar_no', 'pf_no',
        'esic_no', 'uan_no', 'endpoint_headers', 'system_prompt',
    ];

    public static function isNodeTable(string $table): bool
    {
        return isset(self::nodes()[$table]);
    }

    public static function isEdgeTable(string $table): bool
    {
        return isset(self::edges()[$table]);
    }

    /**
     * @return array<string, array{
     *   label: string,
     *   pk: string,
     *   soft_delete: bool,
     *   tenant: string,
     *   properties: array<string, array{column: string, type: string}>,
     *   relationships: list<array{type: string, to_label: string, fk_column: string, nullable: bool}>,
     *   enriches: string|null,
     * }>
     */
    public static function nodes(): array
    {
        return [
            // ── Organizational Management ────────────────────────────────
            'school_setup' => [
                'label' => 'Organization',
                'pk' => 'id',
                'soft_delete' => true,
                // The organisation IS its own tenant: sub_institute_id on the
                // node equals school_setup.id (doc §3.1). The outbox row's
                // own sub_institute_id already carries this — the trigger
                // sets it to NEW.id, verified directly against the live
                // g2g_kg_school_setup_ai trigger body.
                'tenant' => 'outbox',
                'properties' => [
                    'orgId' => ['column' => 'id', 'type' => 'int'],
                    'name' => ['column' => 'SchoolName', 'type' => 'string'],
                    'shortCode' => ['column' => 'ShortCode', 'type' => 'string'],
                    'instituteType' => ['column' => 'institute_type', 'type' => 'string'],
                ],
                'relationships' => [],
                'enriches' => null,
            ],
            'org_details' => [
                // Enriches the Organization node 1:1 rather than creating its
                // own label — doc §4.1 row 2. uid is the PARENT's
                // (Organization) uid, not this table's own pk.
                'label' => 'Organization',
                'pk' => 'id',
                'soft_delete' => false,
                'tenant' => 'outbox',
                'properties' => [
                    'legalName' => ['column' => 'legal_name', 'type' => 'string'],
                    'organizationType' => ['column' => 'organization_type', 'type' => 'string'],
                    'industry' => ['column' => 'industry', 'type' => 'string'],
                    'website' => ['column' => 'website', 'type' => 'string'],
                    'contactEmail' => ['column' => 'email', 'type' => 'string'],
                ],
                'relationships' => [],
                // uid is built from sub_institute_id (the org's own id), not
                // org_details.id — org_details is a 1:1 enrichment, keyed by
                // the organisation it describes, not by its own pk.
                'enriches' => 'tenant_is_org_id',
            ],
            'hrms_departments' => [
                'label' => 'Department',
                'pk' => 'id',
                'soft_delete' => true,
                'tenant' => 'outbox',
                'properties' => [
                    'deptId' => ['column' => 'id', 'type' => 'int'],
                    'name' => ['column' => 'department', 'type' => 'string'],
                    'code' => ['column' => 'code', 'type' => 'string'],
                    'status' => ['column' => 'status', 'type' => 'string'],
                    'parentId' => ['column' => 'parent_id', 'type' => 'int'],
                ],
                'relationships' => [
                    ['type' => 'BELONGS_TO_ORG', 'to_label' => 'Organization', 'fk_column' => 'sub_institute_id', 'nullable' => false],
                    ['type' => 'HAS_PARENT', 'to_label' => 'Department', 'fk_column' => 'parent_id', 'nullable' => true],
                    ['type' => 'HEADED_BY', 'to_label' => 'Person', 'fk_column' => 'head_user_id', 'nullable' => true],
                ],
                'enriches' => null,
            ],
            'tbluser' => [
                'label' => 'Person',
                'pk' => 'id',
                'soft_delete' => true,
                'tenant' => 'outbox',
                'properties' => [
                    'personId' => ['column' => 'id', 'type' => 'int'],
                    'name' => ['column' => 'first_name', 'type' => 'string'],
                    'email' => ['column' => 'email', 'type' => 'string'],
                    'employeeNo' => ['column' => 'employee_no', 'type' => 'string'],
                    'status' => ['column' => 'status', 'type' => 'int'],
                    'joinedDate' => ['column' => 'joined_date', 'type' => 'string'],
                ],
                'relationships' => [
                    ['type' => 'BELONGS_TO_ORG', 'to_label' => 'Organization', 'fk_column' => 'sub_institute_id', 'nullable' => false],
                    ['type' => 'WORKS_IN', 'to_label' => 'Department', 'fk_column' => 'department_id', 'nullable' => true],
                    ['type' => 'HOLDS_JOBROLE', 'to_label' => 'JobRole', 'fk_column' => 'jobtitle_id', 'nullable' => true],
                    ['type' => 'REPORTS_TO', 'to_label' => 'Person', 'fk_column' => 'reporting_manager_id', 'nullable' => true],
                    ['type' => 'HAS_PROFILE', 'to_label' => 'RoleProfile', 'fk_column' => 'user_profile_id', 'nullable' => true],
                ],
                'enriches' => null,
            ],
            'tbluserprofilemaster' => [
                'label' => 'RoleProfile',
                'pk' => 'id',
                'soft_delete' => true,
                'tenant' => 'outbox',
                'properties' => [
                    'profileId' => ['column' => 'id', 'type' => 'int'],
                    'name' => ['column' => 'name', 'type' => 'string'],
                    'roleKey' => ['column' => 'role_key', 'type' => 'string'],
                    'dataScope' => ['column' => 'data_scope', 'type' => 'string'],
                    'status' => ['column' => 'status', 'type' => 'int'],
                ],
                'relationships' => [],
                'enriches' => null,
            ],

            // ── Capability Intelligence ───────────────────────────────────
            's_user_jobrole' => [
                'label' => 'JobRole',
                'pk' => 'id',
                'soft_delete' => true,
                'tenant' => 'outbox',
                'properties' => [
                    'jobRoleId' => ['column' => 'id', 'type' => 'int'],
                    'title' => ['column' => 'jobrole', 'type' => 'string'],
                    'category' => ['column' => 'jobrole_category', 'type' => 'string'],
                    'jobLevel' => ['column' => 'job_level', 'type' => 'string'],
                    'status' => ['column' => 'status', 'type' => 'string'],
                    'catalogueJobRoleId' => ['column' => 'catalogue_jobrole_id', 'type' => 'int'],
                    'performanceExpectation' => ['column' => 'performance_expectation', 'type' => 'string'],
                    'description' => ['column' => 'description', 'type' => 'string'],
                ],
                'relationships' => [
                    ['type' => 'BELONGS_TO_ORG', 'to_label' => 'Organization', 'fk_column' => 'sub_institute_id', 'nullable' => false],
                    ['type' => 'IS_IN_DEPT', 'to_label' => 'Department', 'fk_column' => 'department_id', 'nullable' => true],
                ],
                'enriches' => null,
            ],
            's_user_jobrole_task' => [
                'label' => 'JobRoleTask',
                'pk' => 'id',
                'soft_delete' => true,
                'tenant' => 'outbox',
                'properties' => [
                    'taskId' => ['column' => 'id', 'type' => 'int'],
                    'title' => ['column' => 'task', 'type' => 'string'],
                    'taskType' => ['column' => 'task_type', 'type' => 'string'],
                    'criticalWorkFunction' => ['column' => 'critical_work_function', 'type' => 'string'],
                    'catalogueTaskId' => ['column' => 'catalogue_task_id', 'type' => 'int'],
                    'source' => ['column' => null, 'type' => 'literal', 'literal' => 'tenant'],
                ],
                'relationships' => [
                    ['type' => 'HAS_TASK', 'to_label' => 'JobRole', 'fk_column' => 'jobrole_id', 'nullable' => true, 'reverse' => true],
                ],
                'enriches' => null,
            ],
            's_competency_frameworks' => [
                'label' => 'Framework',
                'pk' => 'id',
                'soft_delete' => true,
                'tenant' => 'outbox',
                'properties' => [
                    'frameworkId' => ['column' => 'id', 'type' => 'int'],
                    'name' => ['column' => 'name', 'type' => 'string'],
                    'version' => ['column' => 'version', 'type' => 'string'],
                    'status' => ['column' => 'status', 'type' => 'string'],
                ],
                'relationships' => [
                    ['type' => 'FOR_JOBROLE', 'to_label' => 'JobRole', 'fk_column' => 'jobrole_id', 'nullable' => true],
                    ['type' => 'FOR_DEPARTMENT', 'to_label' => 'Department', 'fk_column' => 'department_id', 'nullable' => true],
                ],
                'enriches' => null,
            ],
            'competency' => [
                'label' => 'Competency',
                'pk' => 'id',
                'soft_delete' => true,
                'tenant' => 'outbox',
                'properties' => [
                    'competencyId' => ['column' => 'id', 'type' => 'int'],
                    'code' => ['column' => 'code', 'type' => 'string'],
                    'name' => ['column' => 'name', 'type' => 'string'],
                    'competencyType' => ['column' => 'competency_type', 'type' => 'string'],
                    'criticality' => ['column' => 'criticality', 'type' => 'string'],
                    'status' => ['column' => 'status', 'type' => 'string'],
                    'approveStatus' => ['column' => 'approve_status', 'type' => 'string'],
                    'version' => ['column' => 'version', 'type' => 'int'],
                ],
                'relationships' => [],
                'enriches' => null,
            ],

            // KASBA tables: five separate auto-increment PK spaces sharing
            // one label. `kasbaType` is a literal per table (doc §3.1), and
            // the uid builder uses it to disambiguate — see
            // G2gGraphProjector::kasbaUid().
            's_users_skills' => self::kasbaNode('skill'),
            's_user_knowledge' => self::kasbaNode('knowledge'),
            's_user_ability' => self::kasbaNode('ability'),
            's_user_attitude' => self::kasbaNode('attitude'),
            's_user_behaviour' => self::kasbaNode('behaviour'),

            'competency_proficiency_levels' => [
                'label' => 'ProficiencyLevel',
                'pk' => 'id',
                'soft_delete' => false,
                'tenant' => 'outbox',
                'properties' => [
                    'levelId' => ['column' => 'id', 'type' => 'int'],
                    'competencyId' => ['column' => 'competency_id', 'type' => 'int'],
                    'level' => ['column' => 'level', 'type' => 'int'],
                    'descriptor' => ['column' => 'descriptor', 'type' => 'string'],
                    'indicators' => ['column' => 'indicators', 'type' => 'string'],
                ],
                'relationships' => [
                    ['type' => 'HAS_PROFICIENCY_LEVEL', 'to_label' => 'Competency', 'fk_column' => 'competency_id', 'nullable' => false, 'reverse' => true],
                ],
                'enriches' => null,
            ],

            // ── Talent Management ─────────────────────────────────────────
            'talent_job_postings' => [
                'label' => 'JobPosting',
                'pk' => 'id',
                'soft_delete' => true,
                'tenant' => 'outbox',
                'properties' => [
                    'postingId' => ['column' => 'id', 'type' => 'int'],
                    'title' => ['column' => 'title', 'type' => 'string'],
                    'employmentType' => ['column' => 'employment_type', 'type' => 'string'],
                    'workMode' => ['column' => 'work_mode', 'type' => 'string'],
                    'priorityLevel' => ['column' => 'priority_level', 'type' => 'string'],
                    'positions' => ['column' => 'positions', 'type' => 'int'],
                    'status' => ['column' => 'status', 'type' => 'string'],
                ],
                'relationships' => [
                    ['type' => 'IN_DEPARTMENT', 'to_label' => 'Department', 'fk_column' => 'department_id', 'nullable' => true],
                    ['type' => 'FOR_JOBROLE', 'to_label' => 'JobRole', 'fk_column' => 'jobrole_id', 'nullable' => true],
                ],
                'enriches' => null,
            ],
            'talent_job_applications' => [
                'label' => 'JobApplication',
                'pk' => 'id',
                'soft_delete' => true,
                'tenant' => 'outbox',
                'properties' => [
                    'applicationId' => ['column' => 'id', 'type' => 'int'],
                    'candidateName' => ['column' => 'first_name', 'type' => 'string'],
                    'status' => ['column' => 'status', 'type' => 'string'],
                    'appliedDate' => ['column' => 'applied_date', 'type' => 'string'],
                ],
                'relationships' => [
                    ['type' => 'APPLIED_FOR', 'to_label' => 'JobPosting', 'fk_column' => 'job_id', 'nullable' => false],
                ],
                'enriches' => null,
            ],
            'talent_offers' => [
                'label' => 'Offer',
                'pk' => 'id',
                'soft_delete' => false,
                'tenant' => 'outbox',
                'properties' => [
                    'offerId' => ['column' => 'id', 'type' => 'int'],
                    'position' => ['column' => 'position', 'type' => 'string'],
                    'status' => ['column' => 'status', 'type' => 'string'],
                    'startDate' => ['column' => 'start_date', 'type' => 'string'],
                ],
                'relationships' => [
                    ['type' => 'FOR_APPLICATION', 'to_label' => 'JobApplication', 'fk_column' => 'application_id', 'nullable' => false],
                ],
                'enriches' => null,
            ],
            's_performance_goals' => [
                'label' => 'Goal',
                'pk' => 'id',
                'soft_delete' => true,
                'tenant' => 'outbox',
                'properties' => [
                    'goalId' => ['column' => 'id', 'type' => 'int'],
                    'title' => ['column' => 'title', 'type' => 'string'],
                    'category' => ['column' => 'category', 'type' => 'string'],
                    'status' => ['column' => 'status', 'type' => 'string'],
                    'progress' => ['column' => 'progress', 'type' => 'int'],
                ],
                'relationships' => [
                    ['type' => 'HAS_GOAL', 'to_label' => 'Person', 'fk_column' => 'user_id', 'nullable' => false, 'reverse' => true],
                    ['type' => 'TARGETS', 'to_label' => 'Competency', 'fk_column' => 'competency_id', 'nullable' => true],
                ],
                'enriches' => null,
            ],
            's_performance_reviews' => [
                'label' => 'PerformanceReview',
                'pk' => 'id',
                'soft_delete' => true,
                'tenant' => 'outbox',
                'properties' => [
                    'reviewId' => ['column' => 'id', 'type' => 'int'],
                    'stage' => ['column' => 'stage', 'type' => 'string'],
                    'status' => ['column' => 'status', 'type' => 'string'],
                    'overallRating' => ['column' => 'overall_rating', 'type' => 'float'],
                ],
                'relationships' => [
                    ['type' => 'REVIEWED', 'to_label' => 'Person', 'fk_column' => 'user_id', 'nullable' => false, 'reverse' => true],
                    ['type' => 'REVIEWED_BY', 'to_label' => 'Person', 'fk_column' => 'manager_id', 'nullable' => true],
                ],
                'enriches' => null,
            ],
            's_mobility_talent_pools' => [
                'label' => 'TalentPool',
                'pk' => 'id',
                'soft_delete' => true,
                'tenant' => 'outbox',
                'properties' => [
                    'poolId' => ['column' => 'id', 'type' => 'int'],
                    'name' => ['column' => 'name', 'type' => 'string'],
                    'status' => ['column' => 'status', 'type' => 'string'],
                ],
                'relationships' => [],
                'enriches' => null,
            ],

            // ── LMS & Training ─────────────────────────────────────────────
            'sub_std_map' => [
                'label' => 'Course',
                'pk' => 'id',
                'soft_delete' => true,
                'tenant' => 'outbox',
                'properties' => [
                    'courseId' => ['column' => 'id', 'type' => 'int'],
                    'name' => ['column' => 'display_name', 'type' => 'string'],
                    'subjectCode' => ['column' => 'subject_code', 'type' => 'string'],
                    'subjectCategory' => ['column' => 'subject_category', 'type' => 'string'],
                    'status' => ['column' => 'status', 'type' => 'int'],
                ],
                'relationships' => [
                    ['type' => 'FOR_DEPARTMENT', 'to_label' => 'Department', 'fk_column' => 'standard_id', 'nullable' => true],
                ],
                'enriches' => null,
            ],
            'lms_virtual_classroom' => [
                'label' => 'Training',
                'pk' => 'id',
                'soft_delete' => true,
                'tenant' => 'outbox',
                'properties' => [
                    'sessionId' => ['column' => 'id', 'type' => 'int'],
                    'roomName' => ['column' => 'room_name', 'type' => 'string'],
                    'sessionType' => ['column' => 'session_type', 'type' => 'string'],
                    'eventDate' => ['column' => 'event_date', 'type' => 'string'],
                    'status' => ['column' => 'status', 'type' => 'string'],
                ],
                'relationships' => [
                    ['type' => 'FOR_COURSE', 'to_label' => 'Course', 'fk_column' => 'course_id', 'nullable' => true],
                ],
                'enriches' => null,
            ],

            // ── HRIT & Task Management ──────────────────────────────────────
            'hrms_emp_leaves' => [
                'label' => 'LeaveRequest',
                'pk' => 'id',
                'soft_delete' => true,
                'tenant' => 'outbox',
                'properties' => [
                    'leaveId' => ['column' => 'id', 'type' => 'int'],
                    'fromDate' => ['column' => 'from_date', 'type' => 'string'],
                    'toDate' => ['column' => 'to_date', 'type' => 'string'],
                    'days' => ['column' => 'chargeable_days', 'type' => 'float'],
                    'status' => ['column' => 'status', 'type' => 'string'],
                ],
                'relationships' => [
                    ['type' => 'REQUESTED_LEAVE', 'to_label' => 'Person', 'fk_column' => 'user_id', 'nullable' => false, 'reverse' => true],
                    ['type' => 'IN_DEPARTMENT', 'to_label' => 'Department', 'fk_column' => 'department_id', 'nullable' => true],
                ],
                'enriches' => null,
            ],
            'task' => [
                'label' => 'Task',
                'pk' => 'id',
                'soft_delete' => true,
                'tenant' => 'outbox',
                'properties' => [
                    'taskId' => ['column' => 'id', 'type' => 'int'],
                    'title' => ['column' => 'task_title', 'type' => 'string'],
                    'taskType' => ['column' => 'task_type', 'type' => 'string'],
                    'status' => ['column' => 'status', 'type' => 'string'],
                    'approveStatus' => ['column' => 'approve_status', 'type' => 'string'],
                    'taskDate' => ['column' => 'task_date', 'type' => 'string'],
                ],
                'relationships' => [
                    // Doc §5.2: "Person -[:ASSIGNED_TASK]-> Task" and "Person -[:CREATED_TASK]-> Task" —
                    // both point FROM Person TO Task, even though `task` is the node holding both
                    // FK columns, so both need `reverse`. (Found during Phase 1 self-review: ASSIGNED_TASK
                    // was originally declared without `reverse`, which would have written
                    // (Task)-[:ASSIGNED_TASK]->(Person) — backwards relative to the documented model.)
                    ['type' => 'ASSIGNED_TASK', 'to_label' => 'Person', 'fk_column' => 'task_allocated_to', 'nullable' => true, 'reverse' => true],
                    ['type' => 'CREATED_TASK', 'to_label' => 'Person', 'fk_column' => 'task_allocated', 'nullable' => true, 'reverse' => true],
                    ['type' => 'EXECUTES_TASK', 'to_label' => 'JobRoleTask', 'fk_column' => 'jobrole_task_id', 'nullable' => true],
                ],
                'enriches' => null,
            ],

            // ── Sales, Marketing & GTM Intelligence ─────────────────────────
            'crm_organizations' => [
                'label' => 'CrmOrganization',
                'pk' => 'id',
                'soft_delete' => true,
                'tenant' => 'outbox',
                'properties' => [
                    'crmOrgId' => ['column' => 'id', 'type' => 'int'],
                    'name' => ['column' => 'name', 'type' => 'string'],
                    'accountType' => ['column' => 'account_type', 'type' => 'string'],
                    'industry' => ['column' => 'industry', 'type' => 'string'],
                    'rating' => ['column' => 'rating', 'type' => 'string'],
                ],
                'relationships' => [
                    ['type' => 'OWNED_BY', 'to_label' => 'Person', 'fk_column' => 'assigned_to', 'nullable' => true],
                ],
                'enriches' => null,
            ],
            'crm_contacts' => [
                'label' => 'CrmContact',
                'pk' => 'id',
                'soft_delete' => true,
                'tenant' => 'outbox',
                'properties' => [
                    'contactId' => ['column' => 'id', 'type' => 'int'],
                    'name' => ['column' => 'first_name', 'type' => 'string'],
                    'title' => ['column' => 'title', 'type' => 'string'],
                    'isPrimary' => ['column' => 'is_primary', 'type' => 'bool'],
                    'consentStatus' => ['column' => 'consent_status', 'type' => 'string'],
                ],
                'relationships' => [
                    ['type' => 'WORKS_FOR', 'to_label' => 'CrmOrganization', 'fk_column' => 'organization_id', 'nullable' => true],
                    ['type' => 'REPORTS_TO', 'to_label' => 'CrmContact', 'fk_column' => 'reports_to_id', 'nullable' => true],
                ],
                'enriches' => null,
            ],
            'crm_campaigns' => [
                'label' => 'CrmCampaign',
                'pk' => 'id',
                'soft_delete' => true,
                'tenant' => 'outbox',
                'properties' => [
                    'campaignId' => ['column' => 'id', 'type' => 'int'],
                    'name' => ['column' => 'name', 'type' => 'string'],
                    'campaignType' => ['column' => 'campaign_type', 'type' => 'string'],
                    'campaignStatus' => ['column' => 'campaign_status', 'type' => 'string'],
                ],
                'relationships' => [
                    ['type' => 'OWNED_BY', 'to_label' => 'Person', 'fk_column' => 'assigned_to', 'nullable' => true],
                ],
                'enriches' => null,
            ],
            'crm_leads' => [
                'label' => 'CrmLead',
                'pk' => 'id',
                'soft_delete' => true,
                'tenant' => 'outbox',
                'properties' => [
                    'leadId' => ['column' => 'id', 'type' => 'int'],
                    'name' => ['column' => 'first_name', 'type' => 'string'],
                    'company' => ['column' => 'company', 'type' => 'string'],
                    'leadScore' => ['column' => 'lead_score', 'type' => 'int'],
                    'leadStatus' => ['column' => 'lead_status', 'type' => 'string'],
                    'lifecycleStatus' => ['column' => 'lifecycle_status', 'type' => 'string'],
                ],
                'relationships' => [
                    ['type' => 'OWNED_BY', 'to_label' => 'Person', 'fk_column' => 'assigned_to', 'nullable' => true],
                    ['type' => 'FROM_CAMPAIGN', 'to_label' => 'CrmCampaign', 'fk_column' => 'campaign_id', 'nullable' => true],
                    ['type' => 'CONVERTED_TO_ORG', 'to_label' => 'CrmOrganization', 'fk_column' => 'converted_organization_id', 'nullable' => true],
                    ['type' => 'CONVERTED_TO_CONTACT', 'to_label' => 'CrmContact', 'fk_column' => 'converted_contact_id', 'nullable' => true],
                    ['type' => 'CONVERTED_TO_OPPORTUNITY', 'to_label' => 'CrmOpportunity', 'fk_column' => 'converted_opportunity_id', 'nullable' => true],
                ],
                'enriches' => null,
            ],
            'crm_opportunities' => [
                'label' => 'CrmOpportunity',
                'pk' => 'id',
                'soft_delete' => true,
                'tenant' => 'outbox',
                'properties' => [
                    'opportunityId' => ['column' => 'id', 'type' => 'int'],
                    'name' => ['column' => 'name', 'type' => 'string'],
                    'salesStage' => ['column' => 'sales_stage', 'type' => 'string'],
                    'amount' => ['column' => 'amount', 'type' => 'float'],
                    'currency' => ['column' => 'currency', 'type' => 'string'],
                    'closingDate' => ['column' => 'closing_date', 'type' => 'string'],
                ],
                'relationships' => [
                    ['type' => 'FOR_ACCOUNT', 'to_label' => 'CrmOrganization', 'fk_column' => 'organization_id', 'nullable' => true],
                    ['type' => 'FROM_CAMPAIGN', 'to_label' => 'CrmCampaign', 'fk_column' => 'campaign_id', 'nullable' => true],
                    ['type' => 'OWNED_BY', 'to_label' => 'Person', 'fk_column' => 'assigned_to', 'nullable' => true],
                ],
                'enriches' => null,
            ],
            'crm_quotes' => [
                'label' => 'CrmQuote',
                'pk' => 'id',
                'soft_delete' => true,
                'tenant' => 'outbox',
                'properties' => [
                    'quoteId' => ['column' => 'id', 'type' => 'int'],
                    'quoteNo' => ['column' => 'quote_no', 'type' => 'string'],
                    'subject' => ['column' => 'subject', 'type' => 'string'],
                    'quoteStage' => ['column' => 'quote_stage', 'type' => 'string'],
                    'total' => ['column' => 'total', 'type' => 'float'],
                ],
                'relationships' => [
                    ['type' => 'FOR_ACCOUNT', 'to_label' => 'CrmOrganization', 'fk_column' => 'organization_id', 'nullable' => true],
                    ['type' => 'QUOTED_FOR', 'to_label' => 'CrmOpportunity', 'fk_column' => 'opportunity_id', 'nullable' => true],
                ],
                'enriches' => null,
            ],
            'crm_sales_orders' => [
                'label' => 'CrmSalesOrder',
                'pk' => 'id',
                'soft_delete' => true,
                'tenant' => 'outbox',
                'properties' => [
                    'salesOrderId' => ['column' => 'id', 'type' => 'int'],
                    'soNo' => ['column' => 'so_no', 'type' => 'string'],
                    'subject' => ['column' => 'subject', 'type' => 'string'],
                    'soStage' => ['column' => 'so_stage', 'type' => 'string'],
                    'total' => ['column' => 'total', 'type' => 'float'],
                ],
                'relationships' => [
                    ['type' => 'FOR_ACCOUNT', 'to_label' => 'CrmOrganization', 'fk_column' => 'organization_id', 'nullable' => true],
                    ['type' => 'FOR_OPPORTUNITY', 'to_label' => 'CrmOpportunity', 'fk_column' => 'opportunity_id', 'nullable' => true],
                    ['type' => 'FROM_QUOTE', 'to_label' => 'CrmQuote', 'fk_column' => 'quote_id', 'nullable' => true],
                ],
                'enriches' => null,
            ],
            'crm_invoices' => [
                'label' => 'CrmInvoice',
                'pk' => 'id',
                'soft_delete' => true,
                'tenant' => 'outbox',
                'properties' => [
                    'invoiceId' => ['column' => 'id', 'type' => 'int'],
                    'invoiceNo' => ['column' => 'invoice_no', 'type' => 'string'],
                    'subject' => ['column' => 'subject', 'type' => 'string'],
                    'invoiceStage' => ['column' => 'invoice_stage', 'type' => 'string'],
                    'total' => ['column' => 'total', 'type' => 'float'],
                    'amountPaid' => ['column' => 'amount_paid', 'type' => 'float'],
                ],
                'relationships' => [
                    ['type' => 'FOR_ACCOUNT', 'to_label' => 'CrmOrganization', 'fk_column' => 'organization_id', 'nullable' => true],
                    ['type' => 'FOR_SALES_ORDER', 'to_label' => 'CrmSalesOrder', 'fk_column' => 'sales_order_id', 'nullable' => true],
                ],
                'enriches' => null,
            ],
            'crm_signal_inbox' => [
                'label' => 'MarketSignal',
                'pk' => 'id',
                'soft_delete' => true,
                'tenant' => 'outbox',
                'properties' => [
                    'signalId' => ['column' => 'id', 'type' => 'int'],
                    'title' => ['column' => 'title', 'type' => 'string'],
                    'sourceName' => ['column' => 'source_name', 'type' => 'string'],
                    'classification' => ['column' => 'classification', 'type' => 'string'],
                    'relevanceScore' => ['column' => 'relevance_score', 'type' => 'float'],
                    'status' => ['column' => 'status', 'type' => 'string'],
                ],
                'relationships' => [
                    ['type' => 'SIGNAL_FOR_ACCOUNT', 'to_label' => 'CrmOrganization', 'fk_column' => 'linked_account_id', 'nullable' => true],
                ],
                'enriches' => null,
            ],
            'gtm_accounts' => [
                'label' => 'GtmAccount',
                'pk' => 'id',
                'soft_delete' => true,
                'tenant' => 'outbox',
                'properties' => [
                    'accountId' => ['column' => 'id', 'type' => 'int'],
                    'name' => ['column' => 'name', 'type' => 'string'],
                    'stage' => ['column' => 'stage', 'type' => 'string'],
                    'icpFitScore' => ['column' => 'icp_fit_score', 'type' => 'int'],
                ],
                'relationships' => [
                    ['type' => 'LINKED_CRM_ORG', 'to_label' => 'CrmOrganization', 'fk_column' => 'crm_organization_id', 'nullable' => true],
                    ['type' => 'OWNED_BY', 'to_label' => 'Person', 'fk_column' => 'owner_user_id', 'nullable' => true],
                ],
                'enriches' => null,
            ],
            'gtm_deals' => [
                'label' => 'GtmDeal',
                'pk' => 'id',
                'soft_delete' => true,
                'tenant' => 'outbox',
                'properties' => [
                    'dealId' => ['column' => 'id', 'type' => 'int'],
                    'name' => ['column' => 'name', 'type' => 'string'],
                    'stage' => ['column' => 'stage', 'type' => 'string'],
                    'amount' => ['column' => 'amount', 'type' => 'float'],
                ],
                'relationships' => [
                    ['type' => 'HAS_DEAL', 'to_label' => 'GtmAccount', 'fk_column' => 'account_id', 'nullable' => false, 'reverse' => true],
                ],
                'enriches' => null,
            ],

            // ── Agentic AI ──────────────────────────────────────────────────
            'agentic_agents' => [
                'label' => 'Agent',
                'pk' => 'id',
                'soft_delete' => true,
                'tenant' => 'outbox',
                'properties' => [
                    'agentId' => ['column' => 'id', 'type' => 'int'],
                    'name' => ['column' => 'name', 'type' => 'string'],
                    'agentType' => ['column' => 'role', 'type' => 'string'],
                    'status' => ['column' => 'status', 'type' => 'string'],
                ],
                'relationships' => [
                    ['type' => 'OWNED_BY_ORG', 'to_label' => 'Organization', 'fk_column' => 'sub_institute_id', 'nullable' => true],
                ],
                'enriches' => null,
            ],
        ];
    }

    private static function kasbaNode(string $kasbaType): array
    {
        return [
            'label' => 'KasbaItem',
            'pk' => 'id',
            'soft_delete' => true,
            'tenant' => 'outbox',
            'kasba_type' => $kasbaType,
            'properties' => [
                'kasbaType' => ['column' => null, 'type' => 'literal', 'literal' => $kasbaType],
                'itemId' => ['column' => 'id', 'type' => 'int'],
                'title' => ['column' => 'title', 'type' => 'string'],
                'category' => ['column' => 'category', 'type' => 'string'],
                'subCategory' => ['column' => 'sub_category', 'type' => 'string'],
            ],
            'relationships' => [],
            'enriches' => null,
        ];
    }

    /**
     * Maps each of the 5 KASBA source tables to its fixed type literal, so
     * G2gGraphProjector can build `g2g:KasbaItem:<tenant>:<type>:<pk>`
     * without re-deriving it from the node definition every call.
     */
    public static function kasbaTypeFor(string $table): ?string
    {
        return [
            's_users_skills' => 'skill',
            's_user_knowledge' => 'knowledge',
            's_user_ability' => 'ability',
            's_user_attitude' => 'attitude',
            's_user_behaviour' => 'behaviour',
        ][$table] ?? null;
    }

    /**
     * @return array<string, array{
     *   type: string,
     *   from: array{label: string, column: string}|null,
     *   to: array{label: string, column: string}|null,
     *   properties: array<string, array{column: string, type: string}>,
     *   soft_delete: bool,
     *   resolver: string|null,
     * }>
     */
    public static function edges(): array
    {
        return [
            'competency_kasba_item' => [
                'type' => 'HAS_KASBA_ITEM',
                'from' => ['label' => 'Competency', 'column' => 'competency_id'],
                // Target uid needs `kasba_type` + `item_id` off the SAME row,
                // not a plain FK — handled by G2gGraphProjector::kasbaItemEdge().
                'to' => null,
                'properties' => [
                    'weight' => ['column' => 'weight', 'type' => 'float'],
                ],
                'soft_delete' => false,
                // Doc §5.1: skipped entirely when item_id IS NULL (label-only state).
                'resolver' => 'competencyKasbaItem',
            ],
            'jobrole_competency_map' => [
                'type' => 'REQUIRES_COMPETENCY',
                'from' => ['label' => 'JobRole', 'column' => 'jobrole_id'],
                'to' => ['label' => 'Competency', 'column' => 'competency_id'],
                'properties' => [
                    'requiredProficiency' => ['column' => 'required_proficiency', 'type' => 'int'],
                    'isMandatory' => ['column' => 'is_mandatory', 'type' => 'bool'],
                ],
                'soft_delete' => false,
                'resolver' => null,
            ],
            's_user_skill_jobrole' => [
                'type' => 'REQUIRES_SKILL',
                'from' => ['label' => 'JobRole', 'column' => 'jobrole_id'],
                // Target is a KasbaItem (kasbaType=skill), not a plain FK to
                // a single-type table — resolver builds that uid.
                'to' => null,
                'properties' => [
                    'requiredProficiency' => ['column' => 'proficiency_level', 'type' => 'string'],
                ],
                'soft_delete' => true,
                'resolver' => 'skillJobroleMap',
            ],
            'jobrole_task_competency_map' => [
                'type' => 'EXERCISES_COMPETENCY',
                'from' => null, // resolves to user_jobrole_task_id OR jobrole_task_id
                'to' => ['label' => 'Competency', 'column' => 'competency_id'],
                'properties' => [],
                'soft_delete' => false,
                'resolver' => 'jobroleTaskCompetencyMap',
            ],
            's_competency_framework_items' => [
                'type' => 'HAS_COMPETENCY',
                'from' => ['label' => 'Framework', 'column' => 'framework_id'],
                'to' => ['label' => 'Competency', 'column' => 'competency_id'],
                'properties' => [
                    'requiredProficiency' => ['column' => 'required_proficiency', 'type' => 'int'],
                ],
                'soft_delete' => true,
                'resolver' => null,
            ],
            'competency_kasba_rating' => [
                'type' => 'RATED',
                'from' => ['label' => 'Person', 'column' => 'user_id'],
                'to' => null, // resolves via kasba_item_id OR (kasba_type, item_id)
                'properties' => [
                    'rating' => ['column' => 'rating', 'type' => 'int'],
                    'source' => ['column' => 'source', 'type' => 'string'],
                    'ratedAt' => ['column' => 'rated_at', 'type' => 'string'],
                ],
                'soft_delete' => false,
                'resolver' => 'kasbaRating',
            ],
            'course_competency_map' => [
                'type' => 'DEVELOPS',
                'from' => ['label' => 'Course', 'column' => 'course_id'],
                'to' => ['label' => 'Competency', 'column' => 'competency_id'],
                'properties' => [
                    'proficiencyLevel' => ['column' => 'proficiency_level', 'type' => 'int'],
                    'isPrimary' => ['column' => 'is_primary', 'type' => 'bool'],
                ],
                'soft_delete' => false,
                'resolver' => null,
            ],
            'lms_course_enroll' => [
                'type' => 'ENROLLED_IN',
                'from' => ['label' => 'Person', 'column' => 'user_id'],
                'to' => ['label' => 'Course', 'column' => 'course_id'],
                'properties' => [
                    'enrollmentId' => ['column' => 'id', 'type' => 'int'],
                    'status' => ['column' => 'status', 'type' => 'string'],
                    'startDate' => ['column' => 'start_date', 'type' => 'string'],
                ],
                'soft_delete' => true,
                'resolver' => null,
            ],
            'lms_assignments' => [
                'type' => 'ASSIGNED_LEARNING',
                'from' => ['label' => 'Person', 'column' => 'user_id'],
                // Target is Competency OR a KasbaItem — dual-id-space
                // resolution, same as Neo4jProjector::projectLearningAssignment().
                'to' => null,
                'properties' => [
                    'assignmentId' => ['column' => 'id', 'type' => 'int'],
                    'courseId' => ['column' => 'course_id', 'type' => 'int'],
                    'status' => ['column' => 'status', 'type' => 'string'],
                    'assignmentType' => ['column' => 'assignment_type', 'type' => 'string'],
                    'source' => ['column' => 'source', 'type' => 'string'],
                ],
                'soft_delete' => true,
                'resolver' => 'learningAssignment',
            ],
            'lms_session_registrations' => [
                'type' => 'ATTENDED',
                'from' => ['label' => 'Person', 'column' => 'user_id'],
                'to' => ['label' => 'Training', 'column' => 'session_id'],
                'properties' => [],
                'soft_delete' => true,
                // Doc §5.1: edge exists only when status = 'attended'.
                'resolver' => 'sessionRegistration',
            ],
            's_mobility_talent_pool_members' => [
                'type' => 'MEMBER_OF',
                'from' => ['label' => 'Person', 'column' => 'user_id'],
                'to' => ['label' => 'TalentPool', 'column' => 'pool_id'],
                'properties' => [
                    'addedOn' => ['column' => 'added_on', 'type' => 'string'],
                ],
                'soft_delete' => false,
                // The outbox row's own sub_institute_id is NULL for this
                // table (verified against the live trigger body) — tenant
                // must be resolved via the parent s_mobility_talent_pools row.
                'resolver' => 'talentPoolMember',
            ],
        ];
    }

    // ── Knowledge Graph browsing support (GraphModuleBrowser / GraphBrowserController) ──
    //
    // Pure additions for the read-only graph-browsing API — nothing above this
    // point is touched, and nothing here changes outbox/drain/backfill behavior.

    /**
     * Every label this schema actually declares a node table for — never the
     * architecture doc's aspirational/planned-extension labels (e.g.
     * Location, Certification), since those have no node table here yet and
     * would always render zero nodes. Also includes the cross-reference
     * labels from `crossReferenceLabels()`: those DO have a real, intentional
     * write path (`G2gGraphProjector::upsertCrossReferenceNode()`, driven by
     * `EnterpriseBrainGraphAdapter`), it's just not a trigger-fed SQL table in
     * `nodes()` — so they belong in the "real labels" set, not the
     * aspirational one.
     */
    public static function labels(): array
    {
        return array_values(array_unique(array_merge(
            array_map(fn (array $def) => $def['label'], self::nodes()),
            array_keys(self::crossReferenceLabels())
        )));
    }

    /**
     * Enterprise Brain cross-reference labels: NOT backed by a `nodes()`
     * entry, because their source (`hpbrain_*`) is a table hp_erp doesn't own
     * — no trigger can be placed on it, so there is no outbox row, backfill
     * checkpoint, or reconcile loop for these the way the 48-table universe
     * has. They're written by `EnterpriseBrainGraphAdapter` +
     * `G2gGraphProjector::upsertCrossReferenceNode()` via the scheduled
     * `g2g:eb-crossref-sync` command instead, and keyed on the `eb:` uid
     * prefix rather than `g2g:` — see `docs/knowledge-graph-architecture-and-model.md`
     * §7. Deliberately kept OUT of `nodes()`/`edges()` so
     * `GraphBackfillCommand`/`GraphReconcileCommand` — which iterate those
     * two maps directly, not `labels()` — stay unaware of them and keep
     * treating only the real trigger-fed universe as backfillable/reconcilable.
     *
     * @return array<string, string> label => originating hpbrain_* touchpoint table
     */
    public static function crossReferenceLabels(): array
    {
        return [
            'EbSignal' => 'hpbrain_signals',
            'EbEvidence' => 'hpbrain_evidence',
            'EbReasoningStep' => 'hpbrain_reasoning_steps',
            'EbEntityMapping' => 'hpbrain_entity_mappings',
        ];
    }

    /** The originating `hpbrain_*` touchpoint table for one cross-reference label, or null if `$label` isn't one. */
    public static function touchpointForLabel(string $label): ?string
    {
        return self::crossReferenceLabels()[$label] ?? null;
    }

    public static function isCrossReferenceLabel(string $label): bool
    {
        return isset(self::crossReferenceLabels()[$label]);
    }

    /**
     * Relationship types `EnterpriseBrainGraphAdapter` produces, on top of
     * `relationshipTypes()`'s own trigger-fed set — needed so
     * `GraphModuleBrowser::assertRelationship()` accepts them (e.g. as a
     * `findPath()` relationship-type filter) even though no `nodes()`/`edges()`
     * entry declares them.
     *
     * - `ABOUT`: `EbSignal` -> the pre-existing `Person`/`Department` G2G node
     *   its `related_entity_type`/`related_entity_id` names (same anchor
     *   `ContextGraphController::resolveKgAnchor()` already resolves).
     * - `IN_DEPARTMENT`: `EbSignal` -> `Department`, via the signal's own
     *   `department_id` column — confirmed live to be set INDEPENDENTLY of
     *   `related_entity_type`/`related_entity_id` (e.g. a signal `ABOUT` a
     *   `Person` still carries its own `department_id`), so this is a
     *   second, genuinely distinct edge, not a duplicate of `ABOUT`.
     * - `EVIDENCE_FOR`: `EbEvidence` -> `EbSignal` (via `signal_id`).
     * - `REASONING_FOR`: `EbReasoningStep` -> `EbSignal` (via `signal_id`).
     *
     * `EbEntityMapping` carries no relationship — it's a standalone catalog
     * entry (source_system/source_entity/source_field ->
     * universal_entity/universal_field), not a pointer to another node.
     *
     * @return string[]
     */
    public static function crossReferenceRelationshipTypes(): array
    {
        return ['ABOUT', 'IN_DEPARTMENT', 'EVIDENCE_FOR', 'REASONING_FOR'];
    }

    public static function knowsLabel(string $label): bool
    {
        return in_array($label, self::labels(), true);
    }

    /** Refuses an unknown label before it can be interpolated into Cypher. */
    public static function assertLabel(string $label): void
    {
        if (! self::knowsLabel($label)) {
            throw new \InvalidArgumentException("Unknown graph label '{$label}' — refusing to interpolate it into Cypher.");
        }
    }

    /** Every `:G2gNode` is MERGEd on `uid` uniformly (doc §3.1) — unlike a per-label natural key. */
    public static function key(string $label): string
    {
        self::assertLabel($label);

        return 'uid';
    }

    /** Every relationship type this schema produces, from column-driven node relationships, edge-table rows, and the cross-reference adapter set. */
    public static function relationshipTypes(): array
    {
        $types = [];

        foreach (self::nodes() as $def) {
            foreach ($def['relationships'] as $rel) {
                $types[$rel['type']] = true;
            }
        }

        foreach (self::edges() as $def) {
            $types[$def['type']] = true;
        }

        foreach (self::crossReferenceRelationshipTypes() as $type) {
            $types[$type] = true;
        }

        return array_keys($types);
    }

    public static function knowsRelationship(string $type): bool
    {
        return in_array($type, self::relationshipTypes(), true);
    }

    /** Refuses an unknown relationship type before it can be interpolated into Cypher. */
    public static function assertRelationship(string $type): void
    {
        if (! self::knowsRelationship($type)) {
            throw new \InvalidArgumentException("Unknown relationship type '{$type}' — refusing to interpolate it into Cypher.");
        }
    }

    /** Reverse of nodes(): every SQL table that feeds one label (KasbaItem alone has 5). */
    public static function tablesForLabel(string $label): array
    {
        return array_keys(array_filter(self::nodes(), fn (array $def) => $def['label'] === $label));
    }

    public const FAMILY_ORGANIZATION = 'organization';
    public const FAMILY_PEOPLE = 'people';
    public const FAMILY_COMPETENCY = 'competency';
    public const FAMILY_TALENT = 'talent';
    public const FAMILY_SALES_CRM_GTM = 'sales_crm_gtm';
    public const FAMILY_AGENTIC_AI = 'agentic_ai';
    /**
     * Unlike the 6 families above, this one is NOT trigger/outbox-fed — its
     * labels come from `crossReferenceLabels()`, written by a scheduled poll
     * against `hpbrain_*` (a table hp_erp doesn't own), not by any of the 48
     * tables in `nodes()`/`edges()`. `GraphModuleBrowser::syncHealthForFamily()`
     * special-cases this family for exactly that reason — see its docblock.
     */
    public const FAMILY_ENTERPRISE_BRAIN = 'enterprise_brain';

    /**
     * Groups this schema's 32 implemented labels into 6 families for the
     * Knowledge Graph browser's module/submodule navigation, mirroring the
     * architecture doc's own section structure (§4.1-§4.7).
     *
     * Deliberately NOT added to `GraphVocabulary::LABEL_FAMILY` — that class's
     * own docblock states it is scoped to what the legacy `Neo4jProjector`
     * pipeline writes, and declaring the full 32-label set there would assert
     * labels it doesn't write are "a maintained part of the graph," which
     * would be false for that pipeline. This schema is the canonical model's
     * own source of truth, so the family grouping for IT lives here.
     */
    public const FAMILY_FOR_LABEL = [
        'Organization' => self::FAMILY_ORGANIZATION,
        'Department' => self::FAMILY_ORGANIZATION,
        'RoleProfile' => self::FAMILY_ORGANIZATION,

        'Person' => self::FAMILY_PEOPLE,
        'LeaveRequest' => self::FAMILY_PEOPLE,
        'Task' => self::FAMILY_PEOPLE,

        'JobRole' => self::FAMILY_COMPETENCY,
        'JobRoleTask' => self::FAMILY_COMPETENCY,
        'Framework' => self::FAMILY_COMPETENCY,
        'Competency' => self::FAMILY_COMPETENCY,
        'KasbaItem' => self::FAMILY_COMPETENCY,
        'ProficiencyLevel' => self::FAMILY_COMPETENCY,
        'Course' => self::FAMILY_COMPETENCY,
        'Training' => self::FAMILY_COMPETENCY,
        'Goal' => self::FAMILY_COMPETENCY,

        'JobPosting' => self::FAMILY_TALENT,
        'JobApplication' => self::FAMILY_TALENT,
        'Offer' => self::FAMILY_TALENT,
        'PerformanceReview' => self::FAMILY_TALENT,
        'TalentPool' => self::FAMILY_TALENT,

        'CrmOrganization' => self::FAMILY_SALES_CRM_GTM,
        'CrmContact' => self::FAMILY_SALES_CRM_GTM,
        'CrmCampaign' => self::FAMILY_SALES_CRM_GTM,
        'CrmLead' => self::FAMILY_SALES_CRM_GTM,
        'CrmOpportunity' => self::FAMILY_SALES_CRM_GTM,
        'CrmQuote' => self::FAMILY_SALES_CRM_GTM,
        'CrmSalesOrder' => self::FAMILY_SALES_CRM_GTM,
        'CrmInvoice' => self::FAMILY_SALES_CRM_GTM,
        'MarketSignal' => self::FAMILY_SALES_CRM_GTM,
        'GtmAccount' => self::FAMILY_SALES_CRM_GTM,
        'GtmDeal' => self::FAMILY_SALES_CRM_GTM,

        'Agent' => self::FAMILY_AGENTIC_AI,

        'EbSignal' => self::FAMILY_ENTERPRISE_BRAIN,
        'EbEvidence' => self::FAMILY_ENTERPRISE_BRAIN,
        'EbReasoningStep' => self::FAMILY_ENTERPRISE_BRAIN,
        'EbEntityMapping' => self::FAMILY_ENTERPRISE_BRAIN,
    ];

    public static function family(string $label): string
    {
        self::assertLabel($label);

        return self::FAMILY_FOR_LABEL[$label] ?? self::FAMILY_ORGANIZATION;
    }

    /** @return string[] every family, in a fixed, human-reasonable display order */
    public static function families(): array
    {
        return [
            self::FAMILY_ORGANIZATION,
            self::FAMILY_PEOPLE,
            self::FAMILY_COMPETENCY,
            self::FAMILY_TALENT,
            self::FAMILY_SALES_CRM_GTM,
            self::FAMILY_AGENTIC_AI,
            self::FAMILY_ENTERPRISE_BRAIN,
        ];
    }

    /** @return string[] labels belonging to one family, in nodes()' own declaration order */
    public static function labelsForFamily(string $family): array
    {
        return array_values(array_filter(
            self::labels(),
            fn (string $label) => self::family($label) === $family
        ));
    }
}
