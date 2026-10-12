<?php

namespace App\Services\Events;

use App\Services\Neo4jService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * PROJECTOR — the Neo4j Organization/Department/JobRole graph. (kind = P)
 *
 * The FIRST working sync for this graph. The thing that looked like a sync
 * before this (Neo4jSyncController::sync()) is dead code: it reads
 * LmsDataContentNeo4j::all(), and that table does not exist in this
 * database, so calling it throws before a single row is read. Separately,
 * even its intent was wrong - it MERGEd `:JobRoles`/`:Departments` (plural),
 * while every read controller (JobRoleGraphController,
 * DepartmentGraphController, OrganizationGraphController) queries
 * `:JobRole`/`:Department` (singular). This class writes the labels the
 * readers actually query.
 *
 * PURE, like every other projector here: it only MERGEs the graph, never
 * invokes a reactor, and is safe to call repeatedly (MERGE, not CREATE).
 *
 * ALSO PROJECTS (Phase 3 step 2): Competency and KasbaItem nodes, and the
 * JobRole-[:REQUIRES_COMPETENCY]->Competency edge, sourced from `competency`
 * + `competency_kasba_item` + `jobrole_competency_map` - not from
 * `s_competency_framework_items`, which holds a second, non-canonical
 * required-proficiency column this product does not actually read from.
 * Proficiency itself is never written here: it is computed on read by
 * ProficiencyService::rollUp(), by design (see EventCatalogue's own
 * docblock on PROFICIENCY IS NOT PROJECTED AT ALL) - this class only
 * projects what a role REQUIRES, never what an employee HAS.
 *
 * KasbaItem nodes are projected only for items with a resolved item_id -
 * a label-only item (item_id null, a documented "holding state" in the
 * source schema) has no stable identity to key a node on, so it is skipped
 * rather than given one invented here.
 *
 * STILL NOT COVERED: the REQUIRES_SKILL/KNOWLEDGE/ABILITY/BEHAVIOUR/ATTITUDE
 * KASBA ontology already in this graph (a different, older layer from the
 * Competency/KasbaItem one above) has no reproducible writer anywhere in
 * this codebase - it was loaded once, outside this app, by a process
 * nobody can find.
 *
 * PHASE 7.2 WIRED THE REST OF departmentController::store(): every formType
 * branch now emits (add/edit department, edit sub_department, the nested
 * sub-department create inside edit-department, and the "import" branch's
 * two insert paths) plus DepartmentManagementController::store()/update()
 * (a separate, newer sub-department surface) and SchoolSetupController's
 * bulk tenant-onboarding inserts. jobroletexonomycontroller::update() is
 * NOT wired and cannot be: its body is dead, commented-out code with no
 * live route reaching it - there is no write to emit an event for. A full
 * audit of this codebase's OTHER legacy CRUD controllers beyond the ones
 * that already fed this projector remains follow-up work, not assumed
 * complete here.
 *
 * PHASE 7.2 ADDED Person-[:REPORTS_TO]->Person, sourced from
 * tbluser.reporting_manager_id via ReportingLineController::applyOne() - the
 * one write path for that column (ReportingLineValidator's cycle check runs
 * before every write). This is the FIRST Person node this graph has; it
 * carries no properties beyond personId yet, because reporting line is all
 * this phase asked for, not a full employee/org-structure Person layer.
 *
 * PHASE 7.3 ADDED Framework-[:HAS_COMPETENCY]->Competency, sourced from
 * `s_competency_frameworks` + `s_competency_framework_items` - previously
 * entirely unprojected. Per-item, not full-replace, because
 * FrameworkController::storeItem()/destroyItem() are per-item endpoints (no
 * wholesale resubmit the way jobrole_competency_map.store() has).
 *
 * PHASE 7.3 ALSO ADDED Person-[:RATED]->KasbaItem, sourced from
 * `competency_kasba_rating` - the measurement side of KASBA, previously
 * entirely absent from the graph (only what a role REQUIRES was projected,
 * never what a person HAS measured against it). Emitted from all five real
 * write paths into that table: RatingWriter::writeItem(),
 * AssessmentScoringService::upsertRating(), KasbaRatingController::store(),
 * KasbaRatingController::storeByItem() and MyRatingController's self-rating
 * writes. Proficiency ITSELF is still never projected - see the note above;
 * this edge is the raw rating event, not the derived level.
 *
 * PHASE 8, ITEM 1 ADDED JobRole-[:REQUIRES_SKILL]->KasbaItem, sourced from
 * `s_user_skill_jobrole` (jobrole_id, skill_id, proficiency_level). This is
 * the KASBA ontology edge this class's own docblock used to list under
 * "STILL NOT COVERED" - loaded once outside this app with no reproducible
 * writer. It has one now: RoleMappingController::upsertCell()/deleteCell(),
 * the additive cell editor for the Role Mapping Matrix. Full-replace is NOT
 * used here - unlike jobrole_competency_map, nothing resubmits the whole
 * matrix at once; one cell is one event, same one-edge-at-a-time shape as
 * projectFrameworkItem(). Legacy writers of the same table
 * (skillLibraryController, jobroleLibraryController, jobroleLibrary1Controller
 * - dead, unrouted) write `skill`/`jobrole` by NAME ONLY and never populate
 * `skill_id`/`jobrole_id`, so they have nothing this by-key projector could
 * use; they are not wired, and said so rather than silently skipped.
 *
 * PHASE 8, ITEM 2 ADDED Competency-[:HAS_PROFICIENCY_LEVEL]->ProficiencyLevel,
 * sourced from `competency_proficiency_levels`. NOT the asked-for
 * Competency-[:HAS_SUBCOMPETENCY]->SubCompetency-[:HAS_INDICATOR]->Indicator -
 * information_schema has no sub_competency or indicator table anywhere in this
 * database. What is real is ONE tier (a competency's own L1-L5 scale) with
 * `indicators` as a free-text PROPERTY of the level, not a separate entity
 * with its own identity. `ProficiencyLevel` is keyed on (competencyId, level);
 * a level whose descriptor AND indicators are both blank is deleted rather
 * than stored empty, mirroring the SQL writer's own rule exactly
 * (CompetencyLibraryCrudController::writeLevels() - "a blank deletes, it does
 * not store an empty string").
 *
 * PHASE 8, ITEM 3 ADDED Person-[:ASSIGNED_LEARNING]->(Competency|KasbaItem),
 * sourced from `lms_assignments` (source='competency'/'certification_renewal').
 * The target label is RESOLVED AT PROJECTION TIME, never assumed:
 * `lms_assignments.competency_id` is, per DevelopmentPlanController's own
 * docblock, "named for one id-space and filled from another" - it holds a real
 * `competency` id when LearningAssigner derived it from course_competency_map,
 * and a `s_users_skills` id when assigned manually through the Library screen.
 * Checked against both tables, tenant-scoped, and skipped (not guessed) if it
 * resolves against neither. The relationship is keyed on `assignmentId` inside
 * the MERGE pattern so one person can carry more than one assignment against
 * the same competency without collapsing them into a single edge.
 *
 * PHASE 8, ITEM 4 ADDED Person-[:HOLDS_JOBROLE]->JobRole - Hierarchy extended
 * to the Person level. No new write path: `employee.role_assigned` already
 * carries `jobrole_id` from all four places that change it
 * (EmployeeFactory::create() on hire, EmployeeDirectoryController::update(),
 * MobilityPromotionController, MobilityTransferController) - this is Neo4jProjector
 * added as a SECOND, independent consumer of that existing event, same pattern
 * EventCatalogue already uses for multi-consumer events like `task.rejected`.
 * There is no separate "Position" table in this schema - s_user_jobrole (the
 * existing JobRole node) already IS the position/role a person holds.
 *
 * PHASE 9 RE-CHECKED Person-[:REPORTS_TO]->Person NOW THAT HOLDS_JOBROLE
 * EXISTS, AND THE ANSWER IS STILL NO. HOLDS_JOBROLE is Person->JobRole, not
 * Person->Person, and `s_user_jobrole` (re-checked column by column) has NO
 * manager/reports-to field of its own - only career-progression columns
 * (`job_level`, `sequence_order`, `has_vertical_progression`,
 * `progression_type`, `related_jobrole`), which describe which ROLE leads to
 * which other ROLE, never which PERSON a role-holder answers to. A job role
 * is held by many people at once (`s_user_jobrole` is a catalogue, not an org
 * chart), so even a role-to-role hierarchy could not be turned into a
 * person-to-person edge without inventing which specific manager each
 * role-holder reports to - exactly the kind of guess EventCatalogue's own
 * docblock warns is "worse than no event, because it looks like history."
 * `tbluser.reporting_manager_id` (projected since Phase 7.2, via
 * projectReportingLine()) remains the ONLY real source, and remains sparse:
 * 8 of 2,490 rows across every tenant on this database, measured 2026-10-10.
 * Phase 9 adds nothing here - the prior finding holds.
 */
class Neo4jProjector
{
    public const CONSUMER = 'neo4j_projector';

    public function __construct(private readonly Neo4jService $neo4j)
    {
    }

    private const HANDLED_TYPES = [
        'organization.changed',
        'department.changed',
        'jobrole.changed',
        'competency.changed',
        'jobrole_competency_map.changed',
        'employee_reporting_line.changed',
        'framework.changed',
        'framework_item.changed',
        'competency_kasba_rating.changed',
        // Phase 8
        'jobrole_skill_map.changed',
        'competency_proficiency_level.changed',
        'learning_assignment.changed',
        'employee.role_assigned',
        // Phase 9
        'course_competency_map.changed',
        'jobrole_task_competency_map.changed',
        'competency_approval.changed',
        'role_mapping_review.changed',
        'performance_goal.changed',
        'talent_pool_member.changed',
        'employee_department.changed',
        'training_attendance.changed',
    ];

    public function handles(string $type): bool
    {
        return in_array($type, self::HANDLED_TYPES, true);
    }

    /**
     * Project one event. Safe to call repeatedly - every write below is a
     * MERGE. A Neo4j failure is caught here (not left to propagate) so one
     * bad event marks itself `failed` in the delivery ledger and catchUp()
     * keeps moving through the rest of the batch, the same way a graph
     * outage degrades on the K-12 side rather than taking the whole run down.
     */
    public function project(object $event): void
    {
        $payload = json_decode((string) $event->payload, true) ?: [];
        $entityId = (int) ($event->entity_id ?? 0);

        try {
            match ($event->type) {
                'organization.changed' => $this->projectOrganization($entityId, $payload),
                'department.changed' => $this->projectDepartment($entityId, $payload),
                'jobrole.changed' => $this->projectJobRole($entityId, $payload),
                'competency.changed' => $this->projectCompetency($entityId, $payload),
                'jobrole_competency_map.changed' => $this->projectJobroleCompetencyMap($entityId, $payload),
                'employee_reporting_line.changed' => $this->projectReportingLine($entityId, $payload),
                'framework.changed' => $this->projectFramework($entityId, $payload),
                'framework_item.changed' => $this->projectFrameworkItem($entityId, $payload),
                'competency_kasba_rating.changed' => $this->projectKasbaRating($entityId, $payload),
                'jobrole_skill_map.changed' => $this->projectJobroleSkillMap($entityId, $payload),
                'competency_proficiency_level.changed' => $this->projectProficiencyLevel($entityId, $payload),
                'learning_assignment.changed' => $this->projectLearningAssignment($entityId, $payload),
                'employee.role_assigned' => $this->projectEmployeeRoleAssigned($entityId, $payload),
                'course_competency_map.changed' => $this->projectCourseCompetencyMap($entityId, $payload),
                'jobrole_task_competency_map.changed' => $this->projectJobroleTaskCompetencyMap($entityId, $payload),
                'competency_approval.changed' => $this->projectCompetencyApprovalFact($entityId, $payload),
                'role_mapping_review.changed' => $this->projectRoleMappingReviewFact($entityId, $payload),
                'performance_goal.changed' => $this->projectPerformanceGoal($entityId, $payload),
                'talent_pool_member.changed' => $this->projectTalentPoolMember($entityId, $payload),
                'employee_department.changed' => $this->projectPersonDepartment($entityId, $payload),
                'training_attendance.changed' => $this->projectTrainingAttendance($entityId, $payload),
                default => null,
            };
        } catch (Throwable $e) {
            Log::warning('Neo4jProjector: failed to project event.', [
                'event_id' => (int) $event->id, 'type' => $event->type, 'error' => $e->getMessage(),
            ]);

            DB::table('g2g_event_delivery')->updateOrInsert(
                ['event_id' => (int) $event->id, 'consumer' => self::CONSUMER],
                ['status' => 'failed', 'attempts' => DB::raw('attempts + 1'), 'last_error' => mb_substr($e->getMessage(), 0, 2000)]
            );

            return;
        }

        DB::table('g2g_event_delivery')->updateOrInsert(
            ['event_id' => (int) $event->id, 'consumer' => self::CONSUMER],
            ['status' => 'done', 'attempts' => DB::raw('attempts + 1'), 'completed_at' => now(), 'last_error' => null]
        );
    }

    /**
     * Phase 7.2 — extracted out of project()'s match arm (previously inline)
     * so a backfill can call the same MERGE directly, without an event
     * envelope or a delivery-ledger row. Public for that reason.
     */
    public function projectOrganization(int $orgId, array $payload): void
    {
        $this->neo4j->getClient()->run(
            'MERGE (o:Organization {orgId: $id}) SET o += $props',
            [
                'id' => $orgId,
                'props' => [
                    'name'     => (string) ($payload['legal_name'] ?? ''),
                    'industry' => (string) ($payload['industry'] ?? ''),
                ],
            ]
        );
    }

    /** Phase 7.2 — same extraction reasoning as projectOrganization(). */
    public function projectDepartment(int $deptId, array $payload): void
    {
        $this->neo4j->getClient()->run(
            'MERGE (d:Department {deptId: $id}) SET d += $props',
            [
                'id' => $deptId,
                'props' => [
                    'name' => (string) ($payload['department'] ?? ''),
                ],
            ]
        );
    }

    /** Phase 7.2 — same extraction reasoning as projectOrganization(). */
    public function projectJobRole(int $jobRoleId, array $payload): void
    {
        $this->neo4j->getClient()->run(
            'MERGE (j:JobRole {jobRoleId: $id}) SET j += $props',
            [
                'id' => $jobRoleId,
                'props' => [
                    'category' => (string) ($payload['jobrole_category'] ?? ''),
                ],
            ]
        );
    }

    /**
     * Competency node + its KasbaItem nodes/edges. `competencyId`/`kasbaType`/
     * `kasbaItemId` are the merge keys the graph's property names use
     * consistently in this class - entityId here is `competency.id`, and
     * `payload['items']` is the exact `items` array the request sent
     * (competency_kasba_item is inserted, not upserted by id, in the SQL
     * source, so there is no per-item row id to key on here either; the
     * resolved item_id is the only stable identity available).
     */
    private function projectCompetency(int $competencyId, array $payload): void
    {
        $this->neo4j->getClient()->run(
            'MERGE (c:Competency {competencyId: $id}) SET c += $props',
            [
                'id' => $competencyId,
                'props' => [
                    'code' => (string) ($payload['code'] ?? ''),
                    'name' => (string) ($payload['name'] ?? ''),
                    'competencyType' => (string) ($payload['competency_type'] ?? ''),
                ],
            ]
        );

        foreach ((array) ($payload['items'] ?? []) as $item) {
            $itemId = $item['item_id'] ?? null;

            if (empty($itemId)) {
                continue; // label-only holding state - no stable identity to key a node on
            }

            $this->neo4j->getClient()->run(
                'MERGE (k:KasbaItem {kasbaType: $type, itemId: $itemId})
                 SET k.weight = $weight
                 WITH k
                 MATCH (c:Competency {competencyId: $competencyId})
                 MERGE (c)-[:HAS_KASBA_ITEM]->(k)',
                [
                    'type' => (string) $item['kasba_type'],
                    'itemId' => (int) $itemId,
                    'weight' => (float) ($item['weight'] ?? 1.0),
                    'competencyId' => $competencyId,
                ]
            );
        }
    }

    /**
     * JobRole-[:REQUIRES_COMPETENCY]->Competency, full-replace to match the
     * SQL source's own sync semantics: jobrole_competency_map.store() deletes
     * any row not in the submitted list, so this removes any edge not in it
     * too, rather than only ever adding.
     */
    private function projectJobroleCompetencyMap(int $jobroleId, array $payload): void
    {
        $items = (array) ($payload['items'] ?? []);
        $keepIds = array_values(array_map(static fn ($item) => (int) $item['competency_id'], $items));

        $this->neo4j->getClient()->run(
            'MATCH (jr:JobRole {jobRoleId: $id})-[r:REQUIRES_COMPETENCY]->(c:Competency)
             WHERE NOT c.competencyId IN $keepIds
             DELETE r',
            ['id' => $jobroleId, 'keepIds' => $keepIds]
        );

        foreach ($items as $item) {
            $this->neo4j->getClient()->run(
                'MERGE (jr:JobRole {jobRoleId: $jobroleId})
                 MERGE (c:Competency {competencyId: $competencyId})
                 MERGE (jr)-[r:REQUIRES_COMPETENCY]->(c)
                 SET r.requiredProficiency = $requiredProficiency, r.isMandatory = $isMandatory',
                [
                    'jobroleId' => $jobroleId,
                    'competencyId' => (int) $item['competency_id'],
                    'requiredProficiency' => (int) $item['required_proficiency'],
                    'isMandatory' => ! empty($item['is_mandatory']),
                ]
            );
        }
    }

    /**
     * Person-[:REPORTS_TO]->Person, full-replace per employee (Phase 7.2).
     *
     * `entityId` is the employee's own tbluser.id, so their :Person node is
     * MERGEd unconditionally first - an employee with no manager yet (the
     * org head, or anyone not assigned one) still gets a node, just no
     * outgoing edge. The existing edge is dropped before writing the new
     * one, same full-replace reasoning as projectJobroleCompetencyMap():
     * ReportingLineController::applyOne() treats manager_id: null as a
     * legitimate clear, and a stale edge left behind would misreport who
     * that person currently reports to.
     */
    private function projectReportingLine(int $employeeId, array $payload): void
    {
        $managerId = $payload['manager_id'] ?? null;

        $this->neo4j->getClient()->run(
            'MERGE (p:Person {personId: $id})',
            ['id' => $employeeId]
        );

        $this->neo4j->getClient()->run(
            'MATCH (p:Person {personId: $id})-[r:REPORTS_TO]->()
             DELETE r',
            ['id' => $employeeId]
        );

        if ($managerId !== null) {
            $this->neo4j->getClient()->run(
                'MERGE (p:Person {personId: $id})
                 MERGE (m:Person {personId: $managerId})
                 MERGE (p)-[:REPORTS_TO]->(m)',
                ['id' => $employeeId, 'managerId' => (int) $managerId]
            );
        }
    }

    /**
     * Framework node only (Phase 7.3). `entityId` is `s_competency_frameworks.id`.
     * Mirrors projectJobRole()'s shape exactly - one MERGE, a handful of scalar
     * props, no edges. Items travel through projectFrameworkItem() instead,
     * because they are written through a different, per-item endpoint than the
     * framework's own metadata.
     */
    public function projectFramework(int $frameworkId, array $payload): void
    {
        $this->neo4j->getClient()->run(
            'MERGE (f:Framework {frameworkId: $id}) SET f += $props',
            [
                'id' => $frameworkId,
                'props' => [
                    'name' => (string) ($payload['name'] ?? ''),
                    'version' => (string) ($payload['version'] ?? ''),
                    'status' => (string) ($payload['status'] ?? ''),
                ],
            ]
        );
    }

    /**
     * Framework-[:HAS_COMPETENCY]->Competency, ONE EDGE AT A TIME (Phase 7.3).
     *
     * Not full-replace like projectJobroleCompetencyMap(): that method's
     * full-replace semantics exist because jobrole_competency_map.store()
     * resubmits the WHOLE list and deletes anything missing from it.
     * `s_competency_framework_items` has no such endpoint -
     * FrameworkController::storeItem() adds or updates exactly one row and
     * destroyItem() soft-deletes exactly one row - so the projector mirrors
     * that one-at-a-time shape via `payload['action']` rather than inferring a
     * full list that was never submitted.
     *
     * `entityId` here is the FRAMEWORK id (the edge's source), matching
     * projectJobroleCompetencyMap()'s convention of keying entityId on the
     * relationship's "requiring" side, not the competency.
     */
    public function projectFrameworkItem(int $frameworkId, array $payload): void
    {
        $competencyId = (int) ($payload['competency_id'] ?? 0);
        if ($competencyId <= 0) {
            return; // nothing to key the edge on
        }

        if (($payload['action'] ?? 'add') === 'remove') {
            $this->neo4j->getClient()->run(
                'MATCH (f:Framework {frameworkId: $frameworkId})-[r:HAS_COMPETENCY]->(c:Competency {competencyId: $competencyId})
                 DELETE r',
                ['frameworkId' => $frameworkId, 'competencyId' => $competencyId]
            );

            return;
        }

        $this->neo4j->getClient()->run(
            'MERGE (f:Framework {frameworkId: $frameworkId})
             MERGE (c:Competency {competencyId: $competencyId})
             MERGE (f)-[r:HAS_COMPETENCY]->(c)
             SET r.requiredProficiency = $requiredProficiency',
            [
                'frameworkId' => $frameworkId,
                'competencyId' => $competencyId,
                'requiredProficiency' => $payload['required_proficiency'] ?? null,
            ]
        );
    }

    /**
     * Person-[:RATED]->KasbaItem (Phase 7.3) - the measurement side of KASBA.
     * `entityId` is the RATED EMPLOYEE's tbluser.id (payload's subject), same
     * entity-is-the-person convention as projectReportingLine().
     *
     * THE KEY RESOLUTION THIS METHOD EXISTS TO DO: the graph's KasbaItem node
     * is keyed on (kasbaType, itemId) - see projectCompetency() - never on
     * competency_kasba_item.id. But competency_kasba_rating is keyed EITHER by
     * kasba_item_id (the SQL surrogate) OR directly by (kasba_type, item_id)
     * - both forms are live (2026_08_21_140000_allow_direct_kasba_item_ratings).
     * So: use (kasba_type, item_id) straight from the payload when the caller
     * already has them (the "direct" write path); otherwise resolve
     * kasba_item_id -> (kasba_type, item_id) via one lookup against
     * competency_kasba_item, same "resolved BY KEY, never guessed" discipline
     * this codebase applies elsewhere (FrameworkController::resolveJobroleId()).
     *
     * A kasba_item_id that resolves to no item_id (a label-only holding state)
     * is skipped, same rule projectCompetency() already applies - no stable
     * identity, no node.
     *
     * Not full-replace: a person has at most one current rating per item by
     * the SQL unique keys (uq_ckr, uq_ckr_direct), so MERGE+SET is sufficient.
     */
    public function projectKasbaRating(int $userId, array $payload): void
    {
        $kasbaType = $payload['kasba_type'] ?? null;
        $itemId = $payload['item_id'] ?? null;

        if (empty($kasbaType) || empty($itemId)) {
            $kasbaItemId = $payload['kasba_item_id'] ?? null;
            if (empty($kasbaItemId)) {
                return; // neither keying form present - nothing to project
            }

            $resolved = DB::table('competency_kasba_item')
                ->where('id', (int) $kasbaItemId)
                ->first(['kasba_type', 'item_id']);

            if (!$resolved || empty($resolved->item_id)) {
                return; // label-only holding state - no stable identity to key a node on
            }

            $kasbaType = $resolved->kasba_type;
            $itemId = $resolved->item_id;
        }

        $this->neo4j->getClient()->run(
            'MERGE (p:Person {personId: $userId})
             MERGE (k:KasbaItem {kasbaType: $kasbaType, itemId: $itemId})
             MERGE (p)-[r:RATED]->(k)
             SET r.rating = $rating, r.source = $source, r.ratedAt = $ratedAt',
            [
                'userId' => $userId,
                'kasbaType' => (string) $kasbaType,
                'itemId' => (int) $itemId,
                'rating' => (int) ($payload['rating'] ?? 0),
                'source' => (string) ($payload['source'] ?? ''),
                'ratedAt' => (string) ($payload['rated_at'] ?? ''),
            ]
        );
    }

    /**
     * JobRole-[:REQUIRES_SKILL]->KasbaItem (Phase 8, item 1).
     *
     * `entityId` is the JOBROLE id (the edge's source), same "entityId keys on
     * the requiring side" convention projectJobroleCompetencyMap() and
     * projectFrameworkItem() already use. ONE EDGE AT A TIME via
     * `payload['action']`, because RoleMappingController's cell editor is a
     * per-cell endpoint, not a whole-matrix resubmit - the same reasoning
     * projectFrameworkItem() documents for the identical shape.
     *
     * Both ids must be present and positive: a legacy row written by name only
     * (skillLibraryController/jobroleLibraryController/jobroleLibrary1Controller)
     * has no stable identity for either end, and is skipped rather than keyed
     * on a guess.
     */
    public function projectJobroleSkillMap(int $jobroleId, array $payload): void
    {
        $skillId = $payload['skill_id'] ?? null;
        if ($jobroleId <= 0 || empty($skillId)) {
            return; // no stable identity on one or both ends
        }

        if (($payload['action'] ?? 'add') === 'remove') {
            $this->neo4j->getClient()->run(
                'MATCH (jr:JobRole {jobRoleId: $jobroleId})-[r:REQUIRES_SKILL]->(k:KasbaItem {kasbaType: "skill", itemId: $skillId})
                 DELETE r',
                ['jobroleId' => $jobroleId, 'skillId' => (int) $skillId]
            );

            return;
        }

        $this->neo4j->getClient()->run(
            'MERGE (jr:JobRole {jobRoleId: $jobroleId})
             MERGE (k:KasbaItem {kasbaType: "skill", itemId: $skillId})
             MERGE (jr)-[r:REQUIRES_SKILL]->(k)
             SET r.requiredProficiency = $proficiency',
            [
                'jobroleId'   => $jobroleId,
                'skillId'     => (int) $skillId,
                'proficiency' => $payload['proficiency_level'] ?? null,
            ]
        );
    }

    /**
     * Competency-[:HAS_PROFICIENCY_LEVEL]->ProficiencyLevel (Phase 8, item 2).
     *
     * `entityId` is the competency id. `payload['levels']` carries exactly the
     * level rows CompetencyLibraryCrudController::writeLevels() was actually
     * given - not all five, only whichever the caller sent, mirroring that
     * method's own partial-submission shape (a level absent from the payload
     * is left untouched, in SQL and here alike).
     *
     * `ProficiencyLevel` is keyed on (competencyId, level) - composite, because
     * "level 3" is only meaningful per competency. A level whose descriptor AND
     * indicators are both blank is DETACH DELETEd rather than stored empty,
     * the exact "a blank deletes, it does not store an empty string" rule
     * writeLevels() itself enforces on the SQL side.
     */
    public function projectProficiencyLevel(int $competencyId, array $payload): void
    {
        if ($competencyId <= 0) {
            return;
        }

        foreach ((array) ($payload['levels'] ?? []) as $row) {
            $level = (int) ($row['level'] ?? 0);
            if ($level < 1 || $level > 5) {
                continue; // outside the scale is not a level
            }

            $descriptor = trim((string) ($row['descriptor'] ?? ''));
            $indicators = trim((string) ($row['indicators'] ?? ''));

            if ($descriptor === '' && $indicators === '') {
                $this->neo4j->getClient()->run(
                    'MATCH (pl:ProficiencyLevel {competencyId: $competencyId, level: $level})
                     DETACH DELETE pl',
                    ['competencyId' => $competencyId, 'level' => $level]
                );

                continue;
            }

            $this->neo4j->getClient()->run(
                'MERGE (c:Competency {competencyId: $competencyId})
                 MERGE (pl:ProficiencyLevel {competencyId: $competencyId, level: $level})
                 MERGE (c)-[:HAS_PROFICIENCY_LEVEL]->(pl)
                 SET pl.descriptor = $descriptor, pl.indicators = $indicators',
                [
                    'competencyId' => $competencyId,
                    'level'        => $level,
                    'descriptor'   => $descriptor !== '' ? $descriptor : null,
                    'indicators'   => $indicators !== '' ? $indicators : null,
                ]
            );
        }
    }

    /**
     * Person-[:ASSIGNED_LEARNING]->(Competency|KasbaItem) (Phase 8, item 3).
     *
     * `entityId` is the ASSIGNED EMPLOYEE's tbluser.id, same entity-is-the-
     * person convention as projectReportingLine()/projectKasbaRating().
     *
     * THE KEY RESOLUTION THIS METHOD EXISTS TO DO: `lms_assignments.
     * competency_id` is not one id-space. DevelopmentPlanController's own
     * docblock measured it - "This field was named for one id-space and filled
     * from another" - a real `competency` id when LearningAssigner derives it
     * from course_competency_map, a `s_users_skills` id when assigned manually.
     * Resolved here by checking BOTH tables, tenant-scoped, rather than assumed
     * from the caller - the same "resolved BY KEY, never guessed" discipline
     * CompetencyDefinitionController already applies to competency_kasba_item.
     * An id resolving against neither is a dangling pointer and is skipped, not
     * invented a home.
     *
     * Keyed on `assignmentId` INSIDE the relationship pattern, not just the two
     * node ids: one person can be assigned more than one course against the
     * same competency over time (a repeat or a different course), and a MERGE
     * without the assignment id would collapse every one of them into a single
     * edge, destroying that history exactly the way a hard delete-and-reinsert
     * would (see CompetencyLibraryCrudController::update()'s own warning about
     * doing that to competency_kasba_item).
     */
    public function projectLearningAssignment(int $userId, array $payload): void
    {
        $assignmentId = (int) ($payload['assignment_id'] ?? 0);
        if ($userId <= 0 || $assignmentId <= 0) {
            return;
        }

        if (($payload['action'] ?? 'upsert') === 'remove') {
            $this->neo4j->getClient()->run(
                'MATCH ()-[r:ASSIGNED_LEARNING {assignmentId: $assignmentId}]->() DELETE r',
                ['assignmentId' => $assignmentId]
            );

            return;
        }

        $rawCompetencyId = $payload['competency_id'] ?? null;
        $tenant = (int) ($payload['sub_institute_id'] ?? 0);

        if (empty($rawCompetencyId) || $tenant <= 0) {
            return; // nothing to link to, or no tenant to resolve it within
        }
        $competencyId = (int) $rawCompetencyId;

        $isCompetency = DB::table('competency')
            ->where('id', $competencyId)
            ->where('sub_institute_id', $tenant)
            ->exists();

        $targetIsSkill = false;
        if (!$isCompetency) {
            $targetIsSkill = DB::table('s_users_skills')
                ->where('id', $competencyId)
                ->where('sub_institute_id', $tenant)
                ->exists();
        }

        if (!$isCompetency && !$targetIsSkill) {
            return; // dangling id in neither id-space - not invented here
        }

        $props = [
            'courseId'          => (int) ($payload['course_id'] ?? 0),
            'status'            => (string) ($payload['status'] ?? ''),
            'assignmentType'    => (string) ($payload['assignment_type'] ?? ''),
            'developmentPlanId' => $payload['development_plan_id'] ?? null,
            'source'            => (string) ($payload['source'] ?? ''),
        ];

        if ($isCompetency) {
            $this->neo4j->getClient()->run(
                'MERGE (p:Person {personId: $userId})
                 MERGE (c:Competency {competencyId: $competencyId})
                 MERGE (p)-[r:ASSIGNED_LEARNING {assignmentId: $assignmentId}]->(c)
                 SET r += $props',
                ['userId' => $userId, 'competencyId' => $competencyId, 'assignmentId' => $assignmentId, 'props' => $props]
            );

            return;
        }

        $this->neo4j->getClient()->run(
            'MERGE (p:Person {personId: $userId})
             MERGE (k:KasbaItem {kasbaType: "skill", itemId: $competencyId})
             MERGE (p)-[r:ASSIGNED_LEARNING {assignmentId: $assignmentId}]->(k)
             SET r += $props',
            ['userId' => $userId, 'competencyId' => $competencyId, 'assignmentId' => $assignmentId, 'props' => $props]
        );
    }

    /**
     * Person-[:HOLDS_JOBROLE]->JobRole (Phase 8, item 4) - Hierarchy extended to
     * the Person level. Full-replace per employee, same reasoning as
     * projectReportingLine(): a role change is a CLEAR of the old edge plus a
     * MERGE of the new one, not an addition, because tbluser.jobtitle_id holds
     * exactly one current role.
     *
     * `entityId` is the employee's tbluser.id. A role_assigned event with no
     * jobrole_id (EmployeeDirectoryController can emit one for a pure
     * department move with no role change) is a no-op here: nothing is cleared,
     * because nothing told this method the role actually changed.
     *
     * There is no separate Position node: s_user_jobrole (JobRole) already is
     * the position/role a person holds in this schema.
     */
    public function projectEmployeeRoleAssigned(int $userId, array $payload): void
    {
        if ($userId <= 0) {
            return;
        }

        $jobroleId = $payload['jobrole_id'] ?? null;
        if (empty($jobroleId)) {
            return; // this emission did not carry a role - nothing changed here
        }

        $this->neo4j->getClient()->run(
            'MERGE (p:Person {personId: $userId})
             WITH p
             OPTIONAL MATCH (p)-[r:HOLDS_JOBROLE]->()
             DELETE r',
            ['userId' => $userId]
        );

        $this->neo4j->getClient()->run(
            'MERGE (p:Person {personId: $userId})
             MERGE (j:JobRole {jobRoleId: $jobroleId})
             MERGE (p)-[:HOLDS_JOBROLE]->(j)',
            ['userId' => $userId, 'jobroleId' => (int) $jobroleId]
        );
    }

    /**
     * Course-[:DEVELOPS]->Competency (Phase 9, item 1), from
     * `course_competency_map` - previously entirely unprojected despite having
     * two SHIPPED consumers on the SQL side (LearningAssigner,
     * RemediationRecommender).
     *
     * `entityId` is the COURSE id (`sub_std_map.id`), the edge's source, same
     * "entityId keys on the requiring/offering side" convention
     * projectJobroleCompetencyMap() already uses. FULL-REPLACE, matching
     * CourseCompetencyMapController::store()'s own sync semantics exactly -
     * `destroy()` (which removes one row) re-emits the course's complete
     * remaining list rather than inventing a second, partial event shape.
     */
    public function projectCourseCompetencyMap(int $courseId, array $payload): void
    {
        if ($courseId <= 0) {
            return;
        }

        $items = (array) ($payload['items'] ?? []);
        $keepIds = array_values(array_map(static fn ($item) => (int) $item['competency_id'], $items));

        $this->neo4j->getClient()->run(
            'MATCH (co:Course {courseId: $id})-[r:DEVELOPS]->(c:Competency)
             WHERE NOT c.competencyId IN $keepIds
             DELETE r',
            ['id' => $courseId, 'keepIds' => $keepIds]
        );

        foreach ($items as $item) {
            $this->neo4j->getClient()->run(
                'MERGE (co:Course {courseId: $courseId})
                 MERGE (c:Competency {competencyId: $competencyId})
                 MERGE (co)-[r:DEVELOPS]->(c)
                 SET r.proficiencyLevel = $proficiencyLevel, r.isPrimary = $isPrimary',
                [
                    'courseId' => $courseId,
                    'competencyId' => (int) $item['competency_id'],
                    'proficiencyLevel' => isset($item['proficiency_level']) ? (int) $item['proficiency_level'] : null,
                    'isPrimary' => ! empty($item['is_primary']),
                ]
            );
        }
    }

    /**
     * JobRoleTask-[:EXERCISES_COMPETENCY]->Competency (Phase 9, item 2), from
     * `jobrole_task_competency_map` - the one map NOT already covered by the
     * REQUIRES_COMPETENCY (role-level) / REQUIRES_SKILL (role-level) edges.
     *
     * `JobRoleTask` is keyed on (source, taskId), not taskId alone:
     * `JobroleTaskCompetencyMapController::taskKey()` resolves a task to
     * EITHER the global catalogue (`s_jobrole_task`) OR a tenant's own
     * (`s_user_jobrole_task`) - two different id-spaces that would otherwise
     * collide (catalogue id 50 and tenant task id 50 are not the same task).
     *
     * FULL-REPLACE per task, matching store()'s own "delete every row naming
     * this task on EITHER column, then insert the kept ones" semantics -
     * `$entityId` is ignored in favour of re-deriving the exact key from the
     * payload, because entityId alone cannot carry which id-space it is from.
     */
    public function projectJobroleTaskCompetencyMap(int $entityId, array $payload): void
    {
        $catalogueId = $payload['jobrole_task_id'] ?? null;
        $tenantId = $payload['user_jobrole_task_id'] ?? null;

        if (empty($catalogueId) && empty($tenantId)) {
            return; // neither keying form present - nothing to project
        }

        $source = $catalogueId ? 'catalogue' : 'tenant';
        $taskId = (int) ($catalogueId ?: $tenantId);

        $items = (array) ($payload['items'] ?? []);
        $keepIds = array_values(array_map(static fn ($item) => (int) $item['competency_id'], $items));

        $this->neo4j->getClient()->run(
            'MATCH (t:JobRoleTask {source: $source, taskId: $taskId})-[r:EXERCISES_COMPETENCY]->(c:Competency)
             WHERE NOT c.competencyId IN $keepIds
             DELETE r',
            ['source' => $source, 'taskId' => $taskId, 'keepIds' => $keepIds]
        );

        foreach ($items as $item) {
            $this->neo4j->getClient()->run(
                'MERGE (t:JobRoleTask {source: $source, taskId: $taskId})
                 MERGE (c:Competency {competencyId: $competencyId})
                 MERGE (t)-[:EXERCISES_COMPETENCY]->(c)',
                ['source' => $source, 'taskId' => $taskId, 'competencyId' => (int) $item['competency_id']]
            );
        }
    }

    /**
     * Competency Approval (Phase 9, item 3) - the governing doc's own split:
     * approval WORKFLOW stays in SQL (`s_competency_approvals`), the graph
     * only records the FACT that this competency or framework was reviewed.
     *
     * A PROPERTY, not a new edge or a replicated queue: `lastReviewDecision`/
     * `lastReviewedAt` on the node that already exists for other reasons
     * (Competency from `competency.changed`, Framework from
     * `framework.changed`). No pending/approved/rejected STATE MACHINE is
     * mirrored here - only the most recent decision, which is what "a fact
     * noting the competency was reviewed/approved" asks for and no more.
     *
     * `entityId` is the subject's own id (`competency.id` or
     * `s_competency_frameworks.id`); `payload['subject_type']` says which.
     * MERGE, not MATCH: a review fact must land even for a subject whose
     * creating event has not reached this projector yet, same reasoning
     * projectKasbaRating() applies to a Person who has no other graph
     * presence yet.
     */
    public function projectCompetencyApprovalFact(int $entityId, array $payload): void
    {
        if ($entityId <= 0) {
            return;
        }

        $type = (string) ($payload['subject_type'] ?? '');
        $props = [
            'decision' => (string) ($payload['decision'] ?? ''),
            'reviewedAt' => (string) ($payload['reviewed_at'] ?? ''),
        ];

        if ($type === 'competency') {
            $this->neo4j->getClient()->run(
                'MERGE (c:Competency {competencyId: $id})
                 SET c.lastReviewDecision = $decision, c.lastReviewedAt = $reviewedAt',
                ['id' => $entityId] + $props
            );

            return;
        }

        if ($type === 'framework') {
            $this->neo4j->getClient()->run(
                'MERGE (f:Framework {frameworkId: $id})
                 SET f.lastReviewDecision = $decision, f.lastReviewedAt = $reviewedAt',
                ['id' => $entityId] + $props
            );
        }
    }

    /**
     * The role-mapping review's equivalent fact (Phase 9, item 3), on the
     * JobRole the reviewed mapping belongs to - `MappingReviewController`'s
     * subject is a BUNDLE of changes to one role's mapping, not a single
     * competency, so the fact lands on the JobRole rather than on a
     * competency the review payload does not name individually.
     *
     * Skipped (not guessed) when the review carries no resolved jobrole_id -
     * `s_competency_mapping_reviews.jobrole_id` is nullable, resolved BY KEY
     * through `ResolvesJobRoleId`, same "resolved BY KEY, never guessed"
     * discipline as every other id in this class.
     */
    public function projectRoleMappingReviewFact(int $jobroleId, array $payload): void
    {
        if ($jobroleId <= 0) {
            return;
        }

        $this->neo4j->getClient()->run(
            'MERGE (jr:JobRole {jobRoleId: $id})
             SET jr.lastMappingReviewDecision = $decision, jr.lastMappingReviewedAt = $reviewedAt',
            [
                'id' => $jobroleId,
                'decision' => (string) ($payload['decision'] ?? ''),
                'reviewedAt' => (string) ($payload['reviewed_at'] ?? ''),
            ]
        );
    }

    /**
     * Goal-[:TARGETS]->Competency and Person-[:HAS_GOAL]->Goal (Phase 9, item
     * 5), from `s_performance_goals`. `PerformanceCalibrationController` was
     * audited for the same item and has nothing to project: it calibrates
     * `s_performance_reviews.overall_rating` and carries no competency_id
     * anywhere in its schema.
     *
     * `entityId` is the goal's own id. `competency_id` is NULLABLE
     * (TL-02(a)) - "deliver the Q3 migration" develops no particular
     * competency - so a goal with none still gets a Goal node and a HAS_GOAL
     * edge, just no TARGETS edge. Re-verified against the caller's tenant
     * here (not trusted from the payload alone), the same "resolved BY KEY,
     * never guessed" discipline projectLearningAssignment() applies to the
     * same ambiguity on a different table.
     */
    public function projectPerformanceGoal(int $goalId, array $payload): void
    {
        if ($goalId <= 0) {
            return;
        }

        if (($payload['action'] ?? 'upsert') === 'remove') {
            $this->neo4j->getClient()->run(
                'MATCH (g:Goal {goalId: $id}) DETACH DELETE g',
                ['id' => $goalId]
            );

            return;
        }

        $userId = (int) ($payload['user_id'] ?? 0);
        if ($userId <= 0) {
            return;
        }

        $this->neo4j->getClient()->run(
            'MERGE (p:Person {personId: $userId})
             MERGE (g:Goal {goalId: $goalId})
             SET g.title = $title, g.status = $status
             MERGE (p)-[:HAS_GOAL]->(g)',
            [
                'userId' => $userId,
                'goalId' => $goalId,
                'title' => (string) ($payload['title'] ?? ''),
                'status' => (string) ($payload['status'] ?? ''),
            ]
        );

        // Full-replace: a goal targets at most one competency on
        // s_performance_goals (a single nullable column), never a list.
        $this->neo4j->getClient()->run(
            'MATCH (g:Goal {goalId: $id})-[r:TARGETS]->() DELETE r',
            ['id' => $goalId]
        );

        $competencyId = $payload['competency_id'] ?? null;
        $tenant = (int) ($payload['sub_institute_id'] ?? 0);

        if (!empty($competencyId) && $tenant > 0) {
            $owns = DB::table('competency')
                ->where('id', (int) $competencyId)
                ->where('sub_institute_id', $tenant)
                ->exists();

            if ($owns) {
                $this->neo4j->getClient()->run(
                    'MERGE (g:Goal {goalId: $goalId})
                     MERGE (c:Competency {competencyId: $competencyId})
                     MERGE (g)-[:TARGETS]->(c)',
                    ['goalId' => $goalId, 'competencyId' => (int) $competencyId]
                );
            }
        }
    }

    /**
     * Person-[:MEMBER_OF]->TalentPool (Phase 9, item 6). Doc-flagged:
     * deterministic membership only, no LLM layer. `entityId` is the
     * MEMBER's tbluser.id, same entity-is-the-person convention as
     * projectReportingLine()/projectKasbaRating(). One edge added or removed
     * per `MobilityTalentPoolController::addMember()`/`removeMember()` call -
     * not full-replace, because a person can be added to more than one pool
     * independently and nothing here resubmits a whole roster at once.
     */
    public function projectTalentPoolMember(int $userId, array $payload): void
    {
        $poolId = (int) ($payload['pool_id'] ?? 0);
        if ($userId <= 0 || $poolId <= 0) {
            return;
        }

        if (($payload['action'] ?? 'add') === 'remove') {
            $this->neo4j->getClient()->run(
                'MATCH (p:Person {personId: $userId})-[r:MEMBER_OF]->(tp:TalentPool {poolId: $poolId})
                 DELETE r',
                ['userId' => $userId, 'poolId' => $poolId]
            );

            return;
        }

        $this->neo4j->getClient()->run(
            'MERGE (p:Person {personId: $userId})
             MERGE (tp:TalentPool {poolId: $poolId})
             SET tp.name = $name
             MERGE (p)-[:MEMBER_OF]->(tp)',
            ['userId' => $userId, 'poolId' => $poolId, 'name' => (string) ($payload['pool_name'] ?? '')]
        );
    }

    /**
     * Person-[:WORKS_IN]->Department (Phase 9, item 6), full-replace per
     * employee - same shape as projectReportingLine(): a department move is a
     * CLEAR of the old edge plus a MERGE of the new one, never an addition,
     * because `tbluser.department_id` holds exactly one current department.
     *
     * Gives the graph side of "transfer impact on department skill coverage"
     * a Person<->Department edge to traverse, and gives
     * `SkillHeatmapController`'s graph-backed drill-down the same thing.
     *
     * ONLY WIRED FROM `MobilityTransferController::completeTransferInProfile()`
     * TODAY (Phase 9, item 6's own scope) - coverage is therefore PARTIAL: an
     * employee who has never been moved through that screen carries no
     * WORKS_IN edge yet. Not a full employee-directory backfill; stated here
     * rather than implied complete.
     */
    public function projectPersonDepartment(int $userId, array $payload): void
    {
        if ($userId <= 0) {
            return;
        }

        $deptId = $payload['department_id'] ?? null;

        $this->neo4j->getClient()->run(
            'MERGE (p:Person {personId: $userId})
             WITH p
             OPTIONAL MATCH (p)-[r:WORKS_IN]->()
             DELETE r',
            ['userId' => $userId]
        );

        if (!empty($deptId)) {
            $this->neo4j->getClient()->run(
                'MERGE (p:Person {personId: $userId})
                 MERGE (d:Department {deptId: $deptId})
                 MERGE (p)-[:WORKS_IN]->(d)',
                ['userId' => $userId, 'deptId' => (int) $deptId]
            );
        }
    }

    /**
     * Person-[:ATTENDED]->Training and Training-[:DEVELOPED]->Competency
     * (Phase 9, item 7) - closing the loop with Development Plan's
     * Person-[:ASSIGNED_LEARNING]->Competency (Phase 8, item 3): a person can
     * now be traced from an assignment to the training that actually
     * developed the competency it was for.
     *
     * `entityId` is the ATTENDING EMPLOYEE's tbluser.id, same entity-is-the-
     * person convention as projectKasbaRating(). Emitted only from
     * `LmsSessionController::markAttendance()`, which is the one place
     * `lms_session_registrations.status` can ever become 'attended'.
     *
     * NOT full-replace in the sense of re-submitting a roster: one event
     * carries one person's one status for one session. Reverting AWAY from
     * 'attended' (back to 'registered', or to 'no-show') removes the
     * ATTENDED edge, because the fact it asserted - this person was present -
     * is no longer true; the DEVELOPED edges on the Training node are left
     * alone, since other attendees' edges must not be disturbed by one
     * person's correction.
     */
    public function projectTrainingAttendance(int $userId, array $payload): void
    {
        $sessionId = (int) ($payload['session_id'] ?? 0);
        if ($userId <= 0 || $sessionId <= 0) {
            return;
        }

        $status = (string) ($payload['status'] ?? '');

        if ($status !== 'attended') {
            $this->neo4j->getClient()->run(
                'MATCH (p:Person {personId: $userId})-[r:ATTENDED]->(t:Training {sessionId: $sessionId})
                 DELETE r',
                ['userId' => $userId, 'sessionId' => $sessionId]
            );

            return;
        }

        $this->neo4j->getClient()->run(
            'MERGE (p:Person {personId: $userId})
             MERGE (t:Training {sessionId: $sessionId})
             MERGE (p)-[:ATTENDED]->(t)',
            ['userId' => $userId, 'sessionId' => $sessionId]
        );

        $courseId = $payload['course_id'] ?? null;
        $tenant = (int) ($payload['sub_institute_id'] ?? 0);

        if (!empty($courseId) && $tenant > 0) {
            $competencyIds = DB::table('course_competency_map')
                ->where('sub_institute_id', $tenant)
                ->where('course_id', (int) $courseId)
                ->pluck('competency_id');

            foreach ($competencyIds as $competencyId) {
                $this->neo4j->getClient()->run(
                    'MERGE (t:Training {sessionId: $sessionId})
                     MERGE (c:Competency {competencyId: $competencyId})
                     MERGE (t)-[:DEVELOPED]->(c)',
                    ['sessionId' => $sessionId, 'competencyId' => (int) $competencyId]
                );
            }
        }
    }

    /** Project everything not yet delivered (done OR failed) to this consumer. */
    public function catchUp(int $limit = 500): int
    {
        $events = DB::table('g2g_event as e')
            ->leftJoin('g2g_event_delivery as d', function ($join) {
                $join->on('d.event_id', '=', 'e.id')->where('d.consumer', '=', self::CONSUMER);
            })
            ->whereNull('d.id')
            ->whereIn('e.type', self::HANDLED_TYPES)
            ->orderBy('e.occurred_at')
            ->orderBy('e.id')
            ->limit($limit)
            ->get(['e.*']);

        foreach ($events as $event) {
            $this->project($event);
        }

        return $events->count();
    }

    /** Rebuild, per the same convention as AuditLogProjector::rebuild() — this projector owns no table to truncate, only graph nodes, so only its own ledger is cleared. */
    public function rebuild(): int
    {
        DB::table('g2g_event_delivery')->where('consumer', self::CONSUMER)->delete();

        $done = 0;
        while (($n = $this->catchUp()) > 0) {
            $done += $n;
        }

        return $done;
    }
}
