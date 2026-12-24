<?php

namespace App\Domain\KnowledgeGraph\Analytics;

use App\Services\Neo4jService;
use Throwable;

/**
 * Root-cause analysis for G2G — a FIXED-DEPTH requirement breakdown, not a
 * recursive causal chain: confirmed during audit that G2G's graph declares
 * no competency-to-competency dependency edge, so "root cause" here means
 * "which specific JobRole requirement does this Person fall short of",
 * walking the one real chain the schema has:
 *
 *   Person -[:HOLDS_JOBROLE]-> JobRole -[:REQUIRES_COMPETENCY {requiredProficiency}]-> Competency <-[:RATED {rating}]- (same Person)
 *
 * Two gap types, kept separate (same discipline as K-12's measured-unmet vs
 * unassessed split):
 *   - measured_short: rated, but below the role's required proficiency.
 *   - unassessed: never rated on this competency at all.
 *
 * Also reports the bus-factor (how many OTHER people in the tenant meet the
 * requirement) — a sole-holder gap is a Capacity risk, not just a
 * Capability one.
 */
class CompetencyGapRootCauseEngine
{
    private const MAX_GAPS = 20;

    public function __construct(private readonly Neo4jService $neo4j)
    {
    }

    /**
     * @return array{available: bool, reason?: string, gaps?: array<int, array<string, mixed>>}
     */
    public function forPerson(string $personUid, ?int $tenantId): array
    {
        $cypher = <<<'CYPHER'
        MATCH (p:G2gNode:Person {uid: $personUid})-[:HOLDS_JOBROLE]->(jr:G2gNode:JobRole)-[req:REQUIRES_COMPETENCY]->(c:G2gNode:Competency)
        WHERE ($tenantId IS NULL OR p.sub_institute_id = $tenantId)
        OPTIONAL MATCH (p)-[rated:RATED]->(c)
        RETURN jr.uid AS jobRoleUid, jr.title AS jobRoleTitle,
               c.uid AS competencyUid, c.name AS competencyName,
               req.requiredProficiency AS requiredProficiency, req.isMandatory AS isMandatory,
               rated.rating AS rating, rated.ratedAt AS ratedAt
        ORDER BY jr.title, c.name
        LIMIT $limit
        CYPHER;

        try {
            $rows = $this->neo4j->run($cypher, ['personUid' => $personUid, 'tenantId' => $tenantId, 'limit' => self::MAX_GAPS]);
        } catch (Throwable) {
            return ['available' => false, 'reason' => 'neo4j_unavailable'];
        }

        $gaps = [];

        foreach ($rows ?? [] as $row) {
            $required = $row->get('requiredProficiency');
            $rating = $row->get('rating');

            if ($required === null) {
                continue;
            }

            $required = (int) $required;
            $rating = $rating === null ? null : (int) $rating;

            if ($rating !== null && $rating >= $required) {
                continue; // requirement met — not a gap
            }

            $competencyUid = (string) $row->get('competencyUid');
            $busFactor = $this->busFactor($competencyUid, $required, $tenantId);

            $gaps[] = [
                'job_role_uid' => (string) $row->get('jobRoleUid'),
                'job_role_title' => (string) $row->get('jobRoleTitle'),
                'competency_uid' => $competencyUid,
                'competency_name' => (string) $row->get('competencyName'),
                'required_proficiency' => $required,
                'rating' => $rating,
                'is_mandatory' => (bool) $row->get('isMandatory'),
                'type' => $rating === null ? 'unassessed' : 'measured_short',
                'bus_factor' => $busFactor,
                'sole_holder_risk' => $busFactor === 0,
            ];
        }

        return ['available' => true, 'gaps' => $gaps];
    }

    /**
     * How many OTHER people in this tenant meet this competency's required
     * proficiency — 0 means this Person (if they met it) would be the only
     * one, i.e. a real bus-factor exposure. Plain count, no GDS.
     */
    private function busFactor(string $competencyUid, int $requiredProficiency, ?int $tenantId): int
    {
        $cypher = <<<'CYPHER'
        MATCH (p:G2gNode:Person)-[r:RATED]->(c:G2gNode:Competency {uid: $competencyUid})
        WHERE ($tenantId IS NULL OR p.sub_institute_id = $tenantId) AND r.rating >= $required
        RETURN count(DISTINCT p) AS n
        CYPHER;

        try {
            $rows = $this->neo4j->run($cypher, ['competencyUid' => $competencyUid, 'required' => $requiredProficiency, 'tenantId' => $tenantId]);

            return (int) ($rows[0]->get('n') ?? 0);
        } catch (Throwable) {
            return 0;
        }
    }
}
