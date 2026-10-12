<?php

namespace App\Services\Competency;

use App\Services\Neo4jService;
use Illuminate\Support\Facades\DB;

/**
 * Phase 7.4 — pure retrieval for Graph RAG. Assembles the graph context a
 * competency-gap narrative or a skill-match explanation needs (what the role
 * requires, the KASBA items underneath each requirement, and what the person
 * has actually been RATED on) from data `Neo4jProjector` already projects.
 *
 * Mirrors K-12's `App\Services\PAL\Coherence\GraphRagRetriever`: NO LLM CALL
 * ANYWHERE IN THIS CLASS. Retrieval and generation stay two separate steps,
 * so a caller can inspect what was retrieved independently of whether
 * generation succeeds, and a graph outage surfaces as a normal result here
 * (an empty list), never a fabricated answer upstream.
 *
 * ── TENANT SCOPING: THE REAL BOUNDARY IS BY THE CALLER, NOT BY THIS CLASS ──
 *
 * Unlike the SQL tables, no node this method reads carries a
 * `sub_institute_id` property — confirmed against every MERGE in
 * `Neo4jProjector`: `JobRole`, `Competency` and `KasbaItem` nodes carry none.
 * So `contextFor()` CANNOT itself refuse a cross-tenant id; it trusts that
 * `$userId`/`$jobroleId` were ALREADY validated against `$subInstituteId` by
 * the caller before this method is invoked (exactly how
 * `CompetencyGapController::show()` already resolves and checks both before
 * calling `competencyGapFor()`). `$subInstituteId` is accepted and used only
 * to re-verify that ownership in SQL before any Cypher runs — never to filter
 * the graph query itself, which has no such property to filter on. A caller
 * that skips the SQL ownership check and calls this directly could read
 * another organisation's role graph; don't do that (see
 * `ToolController::invoke()`'s `graph_context` branch for how a second,
 * untrusted caller is expected to re-check ownership itself).
 *
 * ── WHAT THIS DOES NOT TOUCH ────────────────────────────────────────────────
 *
 * Proficiency (the derived roll-up level) is never read from the graph here,
 * because it is never written there — `ProficiencyService::rollUp()` remains
 * the one place that number comes from, by design (`Neo4jProjector`'s own
 * docblock). This class retrieves the RAW rating edges and the requirement
 * structure; it is the caller's job (e.g. `CompetencyGapController`) to keep
 * passing its own SQL-derived gap numbers as the thing being explained, not
 * to let this context replace them.
 */
class GraphRagRetriever
{
    public function __construct(private readonly Neo4jService $neo4j)
    {
    }

    /**
     * Everything a narrative or match-explanation needs for one person
     * against one job role: what the role requires, each requirement's
     * KASBA items, and which of those items this person has a RATED edge on.
     *
     * Returns an empty shape (never throws) when the graph has nothing for
     * this role yet — e.g. before `jobrole_competency_map.changed` has ever
     * been emitted for it, or before Task 3's rating events have been
     * backfilled for historical rows. A graph outage degrades the same way:
     * caught by the caller, reported as "no graph context available", never
     * silently fabricated into the narrative.
     *
     * @return array{
     *   jobrole_id: int,
     *   user_id: int,
     *   required_competencies: array<int, array{
     *     competency_id:int, name:string, required_proficiency:int|null, is_mandatory:bool,
     *     kasba_items: array<int, array{kasba_type:string, item_id:int, weight:float}>
     *   }>,
     *   person_ratings: array<int, array{kasba_type:string, item_id:int, rating:int, source:string, rated_at:string}>
     * }
     */
    public function contextFor(int $subInstituteId, int $userId, int $jobroleId): array
    {
        $empty = [
            'jobrole_id' => $jobroleId,
            'user_id' => $userId,
            'required_competencies' => [],
            'person_ratings' => [],
        ];

        // Ownership re-check, in SQL, before any Cypher runs — see the class
        // docblock: the graph itself has no sub_institute_id property to
        // filter on, so this is the only place that boundary can be enforced.
        $jobroleOwned = DB::table('s_user_jobrole')
            ->where('id', $jobroleId)
            ->where('sub_institute_id', $subInstituteId)
            ->whereNull('deleted_at')
            ->exists();

        $userOwned = DB::table('tbluser')
            ->where('id', $userId)
            ->where('sub_institute_id', $subInstituteId)
            ->exists();

        if (!$jobroleOwned || !$userOwned) {
            return $empty;
        }

        $client = $this->neo4j->getClient();

        // One decorrelated query per family, same discipline
        // JobRoleGraphController::show() already uses — not a single
        // multi-OPTIONAL-MATCH, which is the cartesian-product shape that
        // broke that endpoint originally.
        $required = $client->run(
            'MATCH (jr:JobRole {jobRoleId: $jobRoleId})-[r:REQUIRES_COMPETENCY]->(c:Competency)
             RETURN c.competencyId AS competencyId, c.name AS name,
                    r.requiredProficiency AS requiredProficiency, r.isMandatory AS isMandatory
             LIMIT 100',
            ['jobRoleId' => $jobroleId]
        );

        $competencies = [];
        $competencyIds = [];

        foreach ($required as $row) {
            $competencyId = (int) $row->get('competencyId');
            $competencyIds[] = $competencyId;
            $competencies[$competencyId] = [
                'competency_id' => $competencyId,
                'name' => (string) $row->get('name'),
                'required_proficiency' => $row->get('requiredProficiency'),
                'is_mandatory' => (bool) $row->get('isMandatory'),
                'kasba_items' => [],
            ];
        }

        if ($competencyIds !== []) {
            $items = $client->run(
                'MATCH (c:Competency)-[:HAS_KASBA_ITEM]->(k:KasbaItem)
                 WHERE c.competencyId IN $ids
                 RETURN c.competencyId AS competencyId, k.kasbaType AS kasbaType,
                        k.itemId AS itemId, k.weight AS weight
                 LIMIT 300',
                ['ids' => $competencyIds]
            );

            foreach ($items as $row) {
                $competencyId = (int) $row->get('competencyId');
                if (!isset($competencies[$competencyId])) {
                    continue;
                }
                $competencies[$competencyId]['kasba_items'][] = [
                    'kasba_type' => (string) $row->get('kasbaType'),
                    'item_id' => (int) $row->get('itemId'),
                    'weight' => (float) $row->get('weight'),
                ];
            }
        }

        // What this person has actually been RATED on — Task 3's edge. Empty
        // until that event has fired (or been backfilled) for this person;
        // an empty list here is a normal, reportable state, not an error.
        $ratings = $client->run(
            'MATCH (p:Person {personId: $userId})-[r:RATED]->(k:KasbaItem)
             RETURN k.kasbaType AS kasbaType, k.itemId AS itemId,
                    r.rating AS rating, r.source AS source, r.ratedAt AS ratedAt
             LIMIT 200',
            ['userId' => $userId]
        );

        $personRatings = [];
        foreach ($ratings as $row) {
            $personRatings[] = [
                'kasba_type' => (string) $row->get('kasbaType'),
                'item_id' => (int) $row->get('itemId'),
                'rating' => (int) $row->get('rating'),
                'source' => (string) $row->get('source'),
                'rated_at' => (string) $row->get('ratedAt'),
            ];
        }

        return [
            'jobrole_id' => $jobroleId,
            'user_id' => $userId,
            'required_competencies' => array_values($competencies),
            'person_ratings' => $personRatings,
        ];
    }
}
