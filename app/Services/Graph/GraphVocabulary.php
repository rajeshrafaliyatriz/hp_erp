<?php

namespace App\Services\Graph;

/**
 * Phase 7.1 — G2G's first declared graph vocabulary.
 *
 * G2G had no vocabulary file at all before this: `Neo4jProjector` MERGEs
 * labels directly, with nothing to validate against. This mirrors
 * hpbrain_backend's `Domain\Graph\GraphVocabulary` — same family NAMES where
 * the concept is shared (`organization`), a new `competency` family for the
 * JobRole/Competency/KasbaItem layer EB and K-12 don't have.
 *
 * SCOPED TO WHAT NEO4JPROJECTOR ACTUALLY WRITES TODAY. The live graph also
 * carries older REQUIRES_SKILL/KNOWLEDGE/ABILITY/BEHAVIOUR/ATTITUDE edges
 * from a load process nobody can find or reproduce (see Neo4jProjector's own
 * docblock, "STILL NOT COVERED"). Declaring those here would assert they are
 * a maintained part of the graph, which is false — they are a separate,
 * already-flagged finding, not vocabulary.
 */
final class GraphVocabulary
{
    public const FAMILY_ORGANIZATION = 'organization';

    /** JobRole / Competency / KasbaItem — the KASBA-driven role-competency layer. */
    public const FAMILY_COMPETENCY = 'competency';

    public const FAMILY_PEOPLE = 'people';

    /**
     * THE canonical KASBA enum (roadmap §4.5, migration
     * 2026_08_04_120000_align_s_skill_matrix_with_live_schema.php:30, where it
     * is a private, migration-local const and therefore not referenceable
     * from here — this is the first reusable copy). Order matches that
     * migration's.
     *
     * CompetencyDefinitionController::KASBA and
     * FrameworkImportController::DIMENSIONS are the same five, kept as
     * separate re-declarations before this existed — both now point here
     * instead. LibraryController::KASA_TYPES is deliberately NOT one of
     * these: it is four, not five, because 'skill' alone has its own
     * differently-shaped route (jobrole/jobrole-task siblings the other four
     * don't have), not a dropped dimension.
     *
     * hpbrain_backend's KasbaService.php hardcodes this same five-value set
     * independently (no shared vendor path between separate Laravel apps
     * makes that unavoidable) — kept in sync with this list BY HAND. If this
     * array changes, that file's copy must change with it.
     */
    public const KASBA_TYPES = ['skill', 'knowledge', 'ability', 'attitude', 'behaviour'];

    public const LABEL_FAMILY = [
        'Organization' => self::FAMILY_ORGANIZATION,
        'Department' => self::FAMILY_ORGANIZATION,
        'JobRole' => self::FAMILY_COMPETENCY,
        'Competency' => self::FAMILY_COMPETENCY,
        'KasbaItem' => self::FAMILY_COMPETENCY,
        // Phase 7.2 — the graph's first Person node, from the reporting line.
        'Person' => self::FAMILY_PEOPLE,
        // Phase 7.3 — s_competency_frameworks, previously unprojected entirely.
        'Framework' => self::FAMILY_COMPETENCY,
        // Phase 8 — competency_proficiency_levels. NOT "SubCompetency"/"Indicator":
        // see Neo4jProjector::projectProficiencyLevel()'s docblock for why that
        // two-tier shape was never built - there is no table backing it.
        'ProficiencyLevel' => self::FAMILY_COMPETENCY,

        // Phase 9 — the "last remaining batch" items. `course_competency_map`
        // had no graph presence at all: a course DEVELOPS competencies, the
        // same family as JobRole REQUIRES_COMPETENCY.
        'Course' => self::FAMILY_COMPETENCY,
        // jobrole_task_competency_map, one level below JobRole's own
        // REQUIRES_COMPETENCY - see Neo4jProjector::projectJobroleTaskCompetencyMap().
        // Keyed on (source, taskId) because a task id can come from either the
        // GLOBAL catalogue (s_jobrole_task) or a TENANT's own
        // s_user_jobrole_task - two id-spaces that otherwise collide.
        'JobRoleTask' => self::FAMILY_COMPETENCY,
        // s_mobility_talent_pools - pool MEMBERSHIP only (deterministic, no
        // LLM layer per the governing doc).
        'TalentPool' => self::FAMILY_PEOPLE,
        // s_performance_goals - a goal TARGETS at most one competency.
        'Goal' => self::FAMILY_COMPETENCY,
        // lms_virtual_classroom - a training session DEVELOPED the
        // competencies its course maps to, closing the loop with
        // ASSIGNED_LEARNING (Phase 8, item 3).
        'Training' => self::FAMILY_COMPETENCY,
    ];

    /**
     * Relationship type => [human label, family, what produces it].
     *
     * Same shape as hpbrain_backend's GraphVocabulary::RELATIONSHIPS — a
     * provenance clause naming the actual projector method, not a generic
     * "connected to".
     */
    public const RELATIONSHIPS = [
        'has_kasba_item' => [
            'has KASBA item',
            self::FAMILY_COMPETENCY,
            'Neo4jProjector::projectCompetency() on competency.changed — one edge per resolved item_id in competency_kasba_item.',
        ],
        'requires_competency' => [
            'requires competency',
            self::FAMILY_COMPETENCY,
            'Neo4jProjector::projectJobroleCompetencyMap() on jobrole_competency_map.changed — requiredProficiency/isMandatory carried as edge properties, full-replace per the SQL source\'s own sync semantics.',
        ],
        // Phase 7.2 — reporting structure, the roadmap's canonical-source
        // decision: G2G's tbluser.reporting_manager_id (real cycle-detection
        // logic in ReportingLineValidator) over EB's empty, freestanding
        // hpbrain_reporting_structures table. Matches K-12's existing edge
        // name of the same shape (manager -> reports chain).
        'reports_to' => [
            'reports to',
            self::FAMILY_PEOPLE,
            'Neo4jProjector::projectReportingLine() on employee_reporting_line.changed — tbluser.reporting_manager_id, written only through ReportingLineController::applyOne().',
        ],
        // Phase 7.3 — s_competency_frameworks had no graph presence at all.
        // Per-item, not full-replace: s_competency_framework_items is managed by
        // per-item CRUD (FrameworkController::storeItem()/destroyItem()), unlike
        // jobrole_competency_map's wholesale resubmit.
        'has_competency' => [
            'has competency',
            self::FAMILY_COMPETENCY,
            'Neo4jProjector::projectFramework()/projectFrameworkItem() on framework.changed / framework_item.changed — requiredProficiency carried as an edge property, one edge added or removed per FrameworkController::storeItem()/destroyItem() call.',
        ],
        // Phase 7.3 — the measurement side of KASBA, previously entirely absent
        // from the graph (only what a role REQUIRES was projected, never what a
        // person HAS). rating/source/ratedAt are edge properties; Proficiency
        // ITSELF remains computed on read (ProficiencyService::rollUp()) and is
        // deliberately not projected here — this edge is the raw measurement
        // event, not the derived level.
        'rated' => [
            'rated',
            self::FAMILY_COMPETENCY,
            'Neo4jProjector::projectKasbaRating() on competency_kasba_rating.changed — emitted from RatingWriter::writeItem(), AssessmentScoringService::upsertRating(), KasbaRatingController::store()/storeByItem() and MyRatingController\'s self-rating writes; rating/source/ratedAt carried as edge properties, one current edge per (person, item).',
        ],

        // Phase 8, item 1 — the KASBA ontology's REQUIRES_SKILL edge, flagged in
        // Neo4jProjector's own "STILL NOT COVERED" note as having no reproducible
        // writer anywhere in this codebase. It has one now: the real, by-key,
        // 77k-row jobrole<->skill mapping table backing the Competency Library's
        // own "what depends on this row" accounting (LibraryDependantsController).
        'requires_skill' => [
            'requires skill',
            self::FAMILY_COMPETENCY,
            'Neo4jProjector::projectJobroleSkillMap() on jobrole_skill_map.changed — s_user_skill_jobrole (jobrole_id, skill_id, proficiency_level), emitted from RoleMappingController::upsertCell()/deleteCell(), the current additive writer for this table (ResolvesJobRoleId resolves jobrole_id by key; skill_id is carried through from the row as stored).',
        ],

        // Phase 8, item 2 — competency_proficiency_levels (2026_08_24_100000).
        // NOT Competency-[:HAS_SUBCOMPETENCY]->SubCompetency-[:HAS_INDICATOR]->Indicator:
        // no such two-tier table exists anywhere in this schema (information_schema
        // has no sub_competency or indicator table at all). What is real is ONE
        // tier - a competency's own L1-L5 proficiency scale - with `indicators` as
        // a free-text property of the level, not a separate entity with its own
        // identity. Projecting the asked-for shape would be inventing a table.
        'has_proficiency_level' => [
            'has proficiency level',
            self::FAMILY_COMPETENCY,
            'Neo4jProjector::projectProficiencyLevel() on competency_proficiency_level.changed — competency_proficiency_levels, emitted from CompetencyLibraryCrudController::writeLevels(), the one writer for store()/update()/saveLevels().',
        ],

        // Phase 8, item 3 — "skill gap -> assigned learning -> competency",
        // sourced from lms_assignments (source='competency'). The target node is
        // resolved AT PROJECTION TIME, not assumed: lms_assignments.competency_id
        // is, per DevelopmentPlanController's own finding, "named for one id-space
        // and filled from another" - sometimes a real `competency` row (when
        // LearningAssigner derives it from course_competency_map), sometimes a
        // `s_users_skills` row (manual assignment through the Library screen). The
        // edge lands on whichever one the id actually resolves against, tenant-
        // scoped, or is skipped if it resolves against neither.
        'assigned_learning' => [
            'assigned learning for',
            self::FAMILY_COMPETENCY,
            'Neo4jProjector::projectLearningAssignment() on learning_assignment.changed — lms_assignments, emitted from LearningAssignmentController::store()/update()/destroy(), LearningAssigner::dispatch() and RemediationRecommender::dispatch().',
        ],

        // Phase 8, item 4 — Hierarchy extended to the Person level. tbluser has
        // no separate "Position" table; s_user_jobrole (already the JobRole node)
        // IS the position/role a person holds, via tbluser.jobtitle_id /
        // allocated_standards. No new write path needed: `employee.role_assigned`
        // already carries jobrole_id from all four places that change it (hire,
        // directory edit, promotion, transfer) - this adds Neo4jProjector as a
        // second consumer of an event that already exists.
        'holds_jobrole' => [
            'holds job role',
            self::FAMILY_PEOPLE,
            'Neo4jProjector::projectEmployeeRoleAssigned() on employee.role_assigned — tbluser.jobtitle_id/allocated_standards, emitted from EmployeeFactory::create(), EmployeeDirectoryController::update(), MobilityPromotionController and MobilityTransferController.',
        ],

        // Phase 9, item 1 — Course-Competency Map had a real writer
        // (CourseCompetencyMapController) and no graph presence.
        'develops' => [
            'develops competency',
            self::FAMILY_COMPETENCY,
            'Neo4jProjector::projectCourseCompetencyMap() on course_competency_map.changed — proficiencyLevel/isPrimary carried as edge properties, full-replace per CourseCompetencyMapController::store()\'s own sync semantics; destroy() re-emits the course\'s remaining list.',
        ],

        // Phase 9, item 2 — the one jobrole_competency_map/jobrole_skill_map
        // edges did NOT cover: the TASK-level map, one level below JobRole's
        // own REQUIRES_COMPETENCY.
        'exercises_competency' => [
            'exercises competency',
            self::FAMILY_COMPETENCY,
            'Neo4jProjector::projectJobroleTaskCompetencyMap() on jobrole_task_competency_map.changed — JobroleTaskCompetencyMapController::store()/destroy(), full-replace per task (either key column).',
        ],

        // Phase 9, item 5 — s_performance_goals had no graph presence.
        // NULLABLE competency_id (TL-02(a)) means not every goal has one.
        'targets' => [
            'targets competency',
            self::FAMILY_COMPETENCY,
            'Neo4jProjector::projectPerformanceGoal() on performance_goal.changed — PerformanceGoalController::store()/update()/destroy(), one edge per goal, re-verified against the caller\'s tenant before the edge is written.',
        ],
        'has_goal' => [
            'has goal',
            self::FAMILY_COMPETENCY,
            'Neo4jProjector::projectPerformanceGoal() on performance_goal.changed — the same write, Person side.',
        ],

        // Phase 9, item 6 — Talent Pool membership. Doc-flagged: deterministic
        // traversal only, no LLM layer.
        'member_of' => [
            'member of talent pool',
            self::FAMILY_PEOPLE,
            'Neo4jProjector::projectTalentPoolMember() on talent_pool_member.changed — MobilityTalentPoolController::addMember()/removeMember().',
        ],

        // Phase 9, item 6 — Transfer's department move, so a drill-down (and
        // Mobility & Succession's "department skill coverage" read) has a
        // Person<->Department edge to traverse. No new write path beyond one
        // more EventRecorder call inside the SAME transaction
        // completeTransferInProfile() already opens for employee.role_assigned.
        // ONLY WIRED FROM MobilityTransferController TODAY - coverage is
        // therefore partial (only employees transferred through this module
        // carry the edge), not a full employee-directory backfill.
        'works_in' => [
            'works in department',
            self::FAMILY_PEOPLE,
            'Neo4jProjector::projectPersonDepartment() on employee_department.changed — full-replace per employee, emitted from MobilityTransferController::completeTransferInProfile().',
        ],

        // Phase 9, item 7 — Training Records closing the loop with
        // ASSIGNED_LEARNING (Phase 8, item 3): a person who ATTENDED a
        // training session that DEVELOPED a competency they were assigned
        // learning for.
        'attended' => [
            'attended training',
            self::FAMILY_COMPETENCY,
            'Neo4jProjector::projectTrainingAttendance() on training_attendance.changed — LmsSessionController::markAttendance(), status=attended only; reverting away from attended removes the edge.',
        ],
        'developed' => [
            'developed competency',
            self::FAMILY_COMPETENCY,
            'Neo4jProjector::projectTrainingAttendance() on training_attendance.changed — resolved from course_competency_map for the session\'s course_id, tenant-scoped.',
        ],
    ];

    public static function family(string $label): string
    {
        return self::LABEL_FAMILY[$label] ?? self::FAMILY_ORGANIZATION;
    }

    public static function isKnownLabel(string $label): bool
    {
        return isset(self::LABEL_FAMILY[$label]);
    }

    public static function isKnownRelationship(string $type): bool
    {
        return isset(self::RELATIONSHIPS[$type]);
    }

    /** @return array{0: string, 1: string, 2: string} */
    public static function relationship(string $type): array
    {
        return self::RELATIONSHIPS[$type] ?? [$type, self::FAMILY_ORGANIZATION, 'Not declared — needs a provenance clause before it is trusted.'];
    }

    /** @return string[] every family the client may filter by */
    public static function families(): array
    {
        return array_values(array_unique(self::LABEL_FAMILY));
    }
}
