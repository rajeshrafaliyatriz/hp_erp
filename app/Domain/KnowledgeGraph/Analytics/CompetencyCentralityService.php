<?php

namespace App\Domain\KnowledgeGraph\Analytics;

use App\Services\Neo4jService;
use Throwable;

/**
 * Epic 5 — degree centrality for `Competency` nodes.
 *
 * Fan-in on `Competency` via `REQUIRES_COMPETENCY` (job roles) and
 * `EXERCISES_COMPETENCY` (job role tasks) — which competencies the most
 * roles/tasks depend on, i.e. a training-investment chokepoint: lose the
 * capacity to teach it and the most things break.
 *
 * Plain `OPTIONAL MATCH (n)-[r]-() WITH n, count(r) AS degree` — no GDS
 * needed for degree centrality, and none is used. Every call is wrapped so a
 * `Throwable` from Neo4j never escapes to the controller (see
 * `CompetencyRelationshipDiscoveryEngine`'s class docblock for why — same
 * rule, same reasoning, applies here).
 */
class CompetencyCentralityService
{
    private const DEFAULT_LIMIT = 50;

    private const MAX_LIMIT = 200;

    public function __construct(private readonly Neo4jService $neo4j)
    {
    }

    /**
     * Competencies ranked by how many job roles/tasks require or exercise
     * them, highest fan-in first.
     *
     * @return array{available: bool, competencies: array<int, array<string, mixed>>, reason?: string}
     */
    public function competencyFanIn(?int $tenantId, int $limit = self::DEFAULT_LIMIT): array
    {
        $limit = max(1, min($limit, self::MAX_LIMIT));

        $cypher = <<<'CYPHER'
        MATCH (c:G2gNode:Competency)
        WHERE ($tenantId IS NULL OR c.sub_institute_id = $tenantId)
        OPTIONAL MATCH (c)<-[r:REQUIRES_COMPETENCY|EXERCISES_COMPETENCY]-(n:G2gNode)
        WHERE ($tenantId IS NULL OR n.sub_institute_id = $tenantId)
        WITH c, count(r) AS degree,
             count(CASE WHEN type(r) = 'REQUIRES_COMPETENCY' THEN 1 END) AS jobRoleDegree,
             count(CASE WHEN type(r) = 'EXERCISES_COMPETENCY' THEN 1 END) AS jobRoleTaskDegree
        RETURN c.uid AS uid, c.name AS name, degree, jobRoleDegree, jobRoleTaskDegree
        ORDER BY degree DESC
        LIMIT $limit
        CYPHER;

        try {
            $result = $this->neo4j->run($cypher, ['tenantId' => $tenantId, 'limit' => $limit]);
        } catch (Throwable) {
            return ['available' => false, 'reason' => 'neo4j_unavailable', 'competencies' => []];
        }

        $competencies = [];
        $rank = 1;

        foreach ($result ?? [] as $row) {
            $competencies[] = [
                'rank' => $rank++,
                'uid' => (string) $row->get('uid'),
                'name' => (string) $row->get('name'),
                'degree' => (int) $row->get('degree'),
                'requires_competency_degree' => (int) $row->get('jobRoleDegree'),
                'exercises_competency_degree' => (int) $row->get('jobRoleTaskDegree'),
            ];
        }

        return ['available' => true, 'competencies' => $competencies];
    }
}
