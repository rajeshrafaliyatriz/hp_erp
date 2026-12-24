<?php

namespace App\Domain\KnowledgeGraph\Analytics;

use App\Services\Neo4jService;
use Throwable;

/**
 * Pattern Detection for G2G — concentration of the SAME competency gap
 * across a JobRole's holders: "N% of people holding this role fall short
 * of this specific requirement." Threshold (0.40) matches Enterprise
 * Brain's PatternDetector::CONCENTRATION and K-12's
 * PatternGraphReasoningEngine::CONCENTRATION_THRESHOLD exactly, reused
 * rather than invented.
 */
class CompetencyGapPatternEngine
{
    public const CONCENTRATION_THRESHOLD = 0.40;

    /** A role with fewer holders than this is too small to support a concentration claim. */
    private const MIN_ROLE_HOLDERS = 5;

    private const MAX_RESULTS = 50;

    public function __construct(private readonly Neo4jService $neo4j)
    {
    }

    /**
     * @return array{available: bool, reason?: string, concentrations?: array<int, array<string, mixed>>}
     */
    public function roleWideGapConcentration(?int $tenantId): array
    {
        $cypher = <<<'CYPHER'
        MATCH (jr:G2gNode:JobRole)-[req:REQUIRES_COMPETENCY]->(c:G2gNode:Competency)
        WHERE ($tenantId IS NULL OR jr.sub_institute_id = $tenantId)
        MATCH (p:G2gNode:Person)-[:HOLDS_JOBROLE]->(jr)
        WHERE ($tenantId IS NULL OR p.sub_institute_id = $tenantId)
        OPTIONAL MATCH (p)-[rated:RATED]->(c)
        WITH jr, c, req.requiredProficiency AS required, count(DISTINCT p) AS holders,
             count(DISTINCT CASE WHEN rated IS NULL OR rated.rating < req.requiredProficiency THEN p END) AS shortHolders
        WHERE holders >= $minHolders AND shortHolders > 0
        RETURN jr.uid AS jobRoleUid, jr.title AS jobRoleTitle,
               c.uid AS competencyUid, c.name AS competencyName,
               required, holders, shortHolders
        ORDER BY toFloat(shortHolders) / holders DESC
        LIMIT $limit
        CYPHER;

        try {
            $rows = $this->neo4j->run($cypher, ['tenantId' => $tenantId, 'minHolders' => self::MIN_ROLE_HOLDERS, 'limit' => self::MAX_RESULTS]);
        } catch (Throwable) {
            return ['available' => false, 'reason' => 'neo4j_unavailable'];
        }

        $concentrations = [];

        foreach ($rows ?? [] as $row) {
            $holders = (int) $row->get('holders');
            $short = (int) $row->get('shortHolders');
            $share = $holders > 0 ? $short / $holders : 0.0;

            if ($share < self::CONCENTRATION_THRESHOLD) {
                continue;
            }

            $concentrations[] = [
                'job_role_uid' => (string) $row->get('jobRoleUid'),
                'job_role_title' => (string) $row->get('jobRoleTitle'),
                'competency_uid' => (string) $row->get('competencyUid'),
                'competency_name' => (string) $row->get('competencyName'),
                'required_proficiency' => (int) $row->get('required'),
                'holders' => $holders,
                'short_holders' => $short,
                'share' => round($share, 4),
            ];
        }

        return ['available' => true, 'concentrations' => $concentrations];
    }
}
