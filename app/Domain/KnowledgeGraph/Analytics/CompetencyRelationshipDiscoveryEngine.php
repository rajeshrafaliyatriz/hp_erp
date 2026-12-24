<?php

namespace App\Domain\KnowledgeGraph\Analytics;

use App\Services\Neo4jService;
use Throwable;

/**
 * Epic 5 — Intelligent Relationship Discovery & Graph Analytics.
 *
 * Finds relationships the live graph does NOT carry, but that its own real
 * edges already make a reasonable case for. Two families:
 *
 *   - indirect/2-hop discovery: a `JobRole` that doesn't `REQUIRES_COMPETENCY`
 *     a `Competency` directly, even though something it IS connected to
 *     already does.
 *   - common-neighbor / missing-relationship discovery: two `JobRole`s whose
 *     competency requirements heavily overlap, with no shared `TalentPool`
 *     linking them for succession purposes.
 *
 * Every public method returns `['available' => bool, ...]` and NEVER lets a
 * `Throwable` from Neo4j escape — `Neo4jService::run()` itself has no
 * try/catch (see that class's own docblock), so every call here is wrapped.
 * On failure the honest shape is returned, not a guess and not the raw
 * exception message (see `Neo4jTargetGuard`'s own concern about not leaking
 * which Bolt endpoint is in play, and `GraphModuleBrowser::search()`'s
 * pre-existing `'error' => $exception->getMessage()` leak, which this class
 * deliberately does not copy).
 *
 * Every Cypher query here matches `(n:G2gNode:Label)`, never a bare label —
 * see `GraphModuleBrowser`'s class docblock for why an untagged node with the
 * same label name can exist from the older `Neo4jProjector` pipeline.
 *
 * Output rows are shaped to drop straight into
 * `g2g_competency_relationship_candidates` (source_label/source_uid/
 * target_label/target_uid/relationship_type/confidence/evidence/
 * discovery_method) — this class does not write to that table itself; it is
 * a pure reader, and persisting a candidate for review is a decision left to
 * its caller.
 */
class CompetencyRelationshipDiscoveryEngine
{
    private const DEFAULT_LIMIT = 50;

    private const MAX_LIMIT = 200;

    public function __construct(private readonly Neo4jService $neo4j)
    {
    }

    /**
     * Indirect/2-hop discovery: job roles that should probably require a
     * competency their own tasks already exercise, or that a course their
     * people are enrolled in already develops.
     *
     * @return array{available: bool, candidates: array<int, array<string, mixed>>, reason?: string}
     */
    public function discoverIndirectCompetencyRequirements(?int $tenantId, int $limit = self::DEFAULT_LIMIT): array
    {
        $limit = $this->boundLimit($limit);

        try {
            $candidates = array_merge(
                $this->viaJobRoleTasks($tenantId, $limit),
                $this->viaCourseDevelopment($tenantId, $limit)
            );
        } catch (Throwable) {
            return ['available' => false, 'reason' => 'neo4j_unavailable', 'candidates' => []];
        }

        return ['available' => true, 'candidates' => $candidates];
    }

    /**
     * Missing-relationship / common-neighbor discovery: two job roles with
     * heavily overlapping competency requirements but no shared talent pool
     * linking them — a succession path that doesn't exist yet, even though
     * the roles are functionally close.
     *
     * @return array{available: bool, candidates: array<int, array<string, mixed>>, reason?: string}
     */
    public function discoverMissingSuccessionLinks(?int $tenantId, int $minSharedCompetencies = 3, int $limit = self::DEFAULT_LIMIT): array
    {
        $limit = $this->boundLimit($limit);
        $minSharedCompetencies = max(1, $minSharedCompetencies);

        $cypher = <<<'CYPHER'
        MATCH (jr1:G2gNode:JobRole)-[:REQUIRES_COMPETENCY]->(c:G2gNode:Competency)<-[:REQUIRES_COMPETENCY]-(jr2:G2gNode:JobRole)
        WHERE ($tenantId IS NULL OR jr1.sub_institute_id = $tenantId)
          AND ($tenantId IS NULL OR jr2.sub_institute_id = $tenantId)
          AND id(jr1) < id(jr2)
        WITH jr1, jr2, collect(DISTINCT c.uid) AS sharedCompetencyUids, count(DISTINCT c) AS sharedCount
        WHERE sharedCount >= $minShared
        OPTIONAL MATCH (jr1)<-[:HOLDS_JOBROLE]-(:G2gNode:Person)-[:MEMBER_OF]->(pool:G2gNode:TalentPool)<-[:MEMBER_OF]-(:G2gNode:Person)-[:HOLDS_JOBROLE]->(jr2)
        WITH jr1, jr2, sharedCompetencyUids, sharedCount, pool
        WHERE pool IS NULL
        RETURN jr1.uid AS jobRoleUid1, jr1.title AS jobRoleName1,
               jr2.uid AS jobRoleUid2, jr2.title AS jobRoleName2,
               sharedCompetencyUids, sharedCount
        ORDER BY sharedCount DESC
        LIMIT $limit
        CYPHER;

        try {
            $result = $this->neo4j->run($cypher, [
                'tenantId' => $tenantId,
                'minShared' => $minSharedCompetencies,
                'limit' => $limit,
            ]);
        } catch (Throwable) {
            return ['available' => false, 'reason' => 'neo4j_unavailable', 'candidates' => []];
        }

        $candidates = [];

        foreach ($result ?? [] as $row) {
            $sharedCount = (int) $row->get('sharedCount');

            $candidates[] = [
                'source_label' => 'JobRole',
                'source_uid' => (string) $row->get('jobRoleUid1'),
                'source_name' => (string) $row->get('jobRoleName1'),
                'target_label' => 'JobRole',
                'target_uid' => (string) $row->get('jobRoleUid2'),
                'target_name' => (string) $row->get('jobRoleName2'),
                // Not a GraphSchema::knowsRelationship() type — this is a SUGGESTED link the
                // schema does not declare today, which is the entire point of a candidate
                // table: it needs human review before it would ever become a real edge.
                'relationship_type' => 'SUGGESTED_SUCCESSION_LINK',
                'confidence' => $this->confidenceFromCount($sharedCount, 3, 0.95),
                'evidence' => [
                    'shared_competency_uids' => $row->get('sharedCompetencyUids'),
                    'shared_competency_count' => $sharedCount,
                ],
                // NOT 'competency_overlap_no_talent_pool' (33 chars) — the
                // discovery_method column is varchar(32); that literal would
                // truncate (or fail outright under strict mode) on the very
                // first insert. Shortened, not migrated: widening the column
                // is a bigger, unrelated change for a bug this one string
                // literal already fixes on its own.
                'discovery_method' => 'competency_overlap_no_pool',
            ];
        }

        return ['available' => true, 'candidates' => $candidates];
    }

    /**
     * Bridge: `JobRole -[:HAS_TASK]-> JobRoleTask -[:EXERCISES_COMPETENCY]-> Competency`,
     * a genuine 2-hop path on real `GraphSchema` edges, with no direct
     * `REQUIRES_COMPETENCY` from the role itself — "this role should
     * probably also require this competency, its tasks already exercise it."
     *
     * @return array<int, array<string, mixed>>
     */
    private function viaJobRoleTasks(?int $tenantId, int $limit): array
    {
        $cypher = <<<'CYPHER'
        MATCH (jr:G2gNode:JobRole)-[:HAS_TASK]->(t:G2gNode:JobRoleTask)-[:EXERCISES_COMPETENCY]->(c:G2gNode:Competency)
        WHERE ($tenantId IS NULL OR jr.sub_institute_id = $tenantId)
          AND NOT (jr)-[:REQUIRES_COMPETENCY]->(c)
        WITH jr, c, collect(DISTINCT t.uid) AS taskUids, count(DISTINCT t) AS taskCount
        RETURN jr.uid AS jobRoleUid, jr.title AS jobRoleName, c.uid AS competencyUid, c.name AS competencyName,
               taskUids, taskCount
        ORDER BY taskCount DESC
        LIMIT $limit
        CYPHER;

        $result = $this->neo4j->run($cypher, ['tenantId' => $tenantId, 'limit' => $limit]);

        $candidates = [];

        foreach ($result ?? [] as $row) {
            $taskCount = (int) $row->get('taskCount');

            $candidates[] = [
                'source_label' => 'JobRole',
                'source_uid' => (string) $row->get('jobRoleUid'),
                'source_name' => (string) $row->get('jobRoleName'),
                'target_label' => 'Competency',
                'target_uid' => (string) $row->get('competencyUid'),
                'target_name' => (string) $row->get('competencyName'),
                'relationship_type' => 'REQUIRES_COMPETENCY',
                'confidence' => $this->confidenceFromCount($taskCount, 1, 0.9),
                'evidence' => [
                    'bridge' => 'jobrole_task',
                    'exercising_task_uids' => $row->get('taskUids'),
                    'exercising_task_count' => $taskCount,
                ],
                'discovery_method' => 'jobrole_task_bridge',
            ];
        }

        return $candidates;
    }

    /**
     * Bridge: `JobRole <-[:HOLDS_JOBROLE]- Person -[:ENROLLED_IN]-> Course -[:DEVELOPS]-> Competency`.
     *
     * Genuinely 3-hop, not 2 — `GraphSchema` declares no direct `JobRole`-to-
     * `Course` edge at all, so a literal 2-hop "role requires what its course
     * develops" bridge would have to invent one. Bridging through the
     * enrolled person is the real path the schema actually has; narrower
     * than a role-to-course shortcut would be, which is the honest
     * trade-off for not fabricating an edge.
     *
     * @return array<int, array<string, mixed>>
     */
    private function viaCourseDevelopment(?int $tenantId, int $limit): array
    {
        $cypher = <<<'CYPHER'
        MATCH (jr:G2gNode:JobRole)<-[:HOLDS_JOBROLE]-(p:G2gNode:Person)-[:ENROLLED_IN]->(course:G2gNode:Course)-[:DEVELOPS]->(c:G2gNode:Competency)
        WHERE ($tenantId IS NULL OR jr.sub_institute_id = $tenantId)
          AND NOT (jr)-[:REQUIRES_COMPETENCY]->(c)
        WITH jr, c, collect(DISTINCT course.uid) AS courseUids, count(DISTINCT p) AS personCount
        RETURN jr.uid AS jobRoleUid, jr.title AS jobRoleName, c.uid AS competencyUid, c.name AS competencyName,
               courseUids, personCount
        ORDER BY personCount DESC
        LIMIT $limit
        CYPHER;

        $result = $this->neo4j->run($cypher, ['tenantId' => $tenantId, 'limit' => $limit]);

        $candidates = [];

        foreach ($result ?? [] as $row) {
            $personCount = (int) $row->get('personCount');

            $candidates[] = [
                'source_label' => 'JobRole',
                'source_uid' => (string) $row->get('jobRoleUid'),
                'source_name' => (string) $row->get('jobRoleName'),
                'target_label' => 'Competency',
                'target_uid' => (string) $row->get('competencyUid'),
                'target_name' => (string) $row->get('competencyName'),
                'relationship_type' => 'REQUIRES_COMPETENCY',
                'confidence' => $this->confidenceFromCount($personCount, 2, 0.85),
                'evidence' => [
                    'bridge' => 'course_enrollment',
                    'developing_course_uids' => $row->get('courseUids'),
                    'enrolled_person_count' => $personCount,
                ],
                'discovery_method' => 'course_development_bridge',
            ];
        }

        return $candidates;
    }

    /** A bounded, monotonic confidence heuristic — more corroborating evidence, higher confidence, never above `$ceiling`. */
    private function confidenceFromCount(int $count, int $perStep, float $ceiling): float
    {
        return round(min($ceiling, 0.5 + (0.1 * (int) floor($count / max(1, $perStep)))), 4);
    }

    private function boundLimit(int $limit): int
    {
        return max(1, min($limit, self::MAX_LIMIT));
    }
}
