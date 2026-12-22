<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Api\Concerns\ResolvesApiIdentity;
use App\Http\Controllers\Concerns\VerifiesGraphTenantOwnership;
use App\Models\LmsDataContentNeo4j;
use App\Services\Neo4jService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class JobRoleGraphController extends Controller
{
    use ResolvesApiIdentity;
    use VerifiesGraphTenantOwnership;

    protected $neo4jService;

    public function __construct(Neo4jService $neo4jService)
    {
        $this->neo4jService = $neo4jService;
    }

    /**
     * One job role's competency graph.
     *
     * Previously a single query chaining seven independent OPTIONAL MATCHes
     * off the same :JobRole. Independent OPTIONAL MATCHes compose as nested
     * loops, so their row counts multiply rather than add: a role with 189
     * REQUIRES_SKILL edges (real data — "Chief Executives") times its
     * behaviour/knowledge/ability/attitude fan-out exhausted PHP's 512MB
     * limit outright. That is why this endpoint had zero working frontend
     * callers despite being fully wired. Each relationship family is now its
     * own small, correlated query instead.
     *
     * ── EXPLICIT TENANT CHECK, ADDED ─────────────────────────────────────────
     *
     * Previously this method had NO tenant check at all: any caller holding a
     * valid token for ANY organisation could pass any jobRoleId and read that
     * role's graph, because the `:JobRole` node itself carries no
     * sub_institute_id property (confirmed — Neo4jProjector::projectJobRole()
     * only ever sets `category`) and nothing here checked the SQL side
     * either. The route's `api.token` middleware only proves the token is
     * valid, not that the token owner's organisation owns this job role.
     *
     * The boundary is enforced here, in SQL, before any Cypher runs:
     * `s_user_jobrole` DOES carry `sub_institute_id`, so the id is checked
     * against the caller's own tenant (resolved from their token via
     * ResolvesApiIdentity, never from a request parameter — same rule this
     * trait's own docblock states) before the graph is ever touched. A
     * cross-tenant or unresolved caller gets the same empty-graph shape this
     * method already returns for an unknown id, so this check cannot be used
     * to probe whether an id exists in another organisation.
     */
    public function show(Request $request, $jobRoleId)
{
    $tenantId = $this->apiTenantId($request);
    $jobRoleId = (int) $jobRoleId;

    $owned = $this->tenantOwnsRecord('s_user_jobrole', $jobRoleId, $tenantId, 'sub_institute_id', true);

    if (! $owned) {
        return response()->json(['rootNode' => null, 'nodes' => [], 'relationships' => []]);
    }

    $client = $this->neo4jService->getClient();

    $root = $client->run(
        'MATCH (jr:JobRole {jobRoleId: $jobRoleId}) RETURN jr',
        ['jobRoleId' => $jobRoleId]
    )->first();

    if (! $root || ! $root->get('jr')) {
        return response()->json(['rootNode' => null, 'nodes' => [], 'relationships' => []]);
    }

    $rootNode = $this->formatNode($root->get('jr'));
    $nodes = [$rootNode['id'] => $rootNode];
    $relationships = [];
    $skillIds = [];

    // REQUIRES_ATTITUTE (not ...ATTITUDE) is the relationship type actually
    // written to the graph by whatever projector created it — matching the
    // correctly-spelled name silently returns zero rows for every job role
    // (confirmed against live data: 984 real edges, all under this
    // spelling). Match reality, don't "fix" it back to a typo that breaks it.
    //
    // REQUIRES_COMPETENCY added here (the writer's edge,
    // Neo4jProjector::projectJobroleCompetencyMap()) — this JobRole-rooted
    // loop is exactly where it belongs, since the edge really is
    // (:JobRole)-[:REQUIRES_COMPETENCY]->(:Competency).
    //
    // Person-[:REPORTS_TO]->Person is NOT added here, and that is a reported
    // gap, not a silent omission: nothing in Neo4jProjector writes any edge
    // connecting a :JobRole to the :Person nodes who hold it (no
    // Person-[:HOLDS]->JobRole or similar exists either — confirmed by
    // reading every MERGE in Neo4jProjector). REPORTS_TO is a Person<->Person
    // edge with no path from a JobRole node at all today, so surfacing it
    // from this JobRole-rooted endpoint would require either inventing a
    // query parameter this endpoint's contract doesn't have, or guessing a
    // join the graph does not contain. Left out on purpose; the real gap is
    // in the writer (no Person<->JobRole edge exists), not in this reader.
    $families = [
        ['rel' => 'BELONGS_TO_ORG', 'target' => null],
        ['rel' => 'IS_IN_DEPT', 'target' => null],
        ['rel' => 'HAS_PARENT', 'target' => null],
        ['rel' => 'REQUIRES_SKILL', 'target' => 'Skill', 'limit' => 300],
        ['rel' => 'REQUIRES_KNOWLEDGE', 'target' => 'Knowledge', 'limit' => 100],
        ['rel' => 'REQUIRES_ABILITY', 'target' => 'Ability', 'limit' => 100],
        ['rel' => 'REQUIRES_ATTITUTE', 'target' => 'Attitude', 'limit' => 100],
        ['rel' => 'REQUIRES_COMPETENCY', 'target' => 'Competency', 'limit' => 100],
    ];

    foreach ($families as $family) {
        $targetMatch = $family['target'] ? ':'.$family['target'] : '';
        $limit = $family['limit'] ?? 20;

        $result = $client->run(
            "MATCH (jr:JobRole {jobRoleId: \$jobRoleId})-[r:{$family['rel']}]->(n{$targetMatch})
             RETURN r, n LIMIT {$limit}",
            ['jobRoleId' => $jobRoleId]
        );

        foreach ($result as $record) {
            $rawNode = $record->get('n');
            $node = $this->formatNode($rawNode);
            $nodes[$node['id']] = $node;

            if ($family['rel'] === 'REQUIRES_SKILL') {
                $skillIds[] = $rawNode->getId();
            }

            $rel = $record->get('r');
            $relationships[$rel->getId()] = $this->formatRelationship($rel);
        }
    }

    // Behaviours hang off each Skill, not off the job role directly. Pulling
    // them per already-loaded skill (one query, filtered by id) is the same
    // decorrelation as above — chaining this as a third OPTIONAL MATCH onto
    // the skill fan-out is exactly the pattern that caused the blow-up.
    if ($skillIds !== []) {
        $result = $client->run(
            'MATCH (s:Skill)-[r:REQUIRES_BEHAVIOUR]->(b:Behaviour)
             WHERE id(s) IN $skillIds
             RETURN r, b LIMIT 300',
            ['skillIds' => $skillIds]
        );

        foreach ($result as $record) {
            $node = $this->formatNode($record->get('b'));
            $nodes[$node['id']] = $node;
            $rel = $record->get('r');
            $relationships[$rel->getId()] = $this->formatRelationship($rel);
        }
    }

    return response()->json([
        'rootNode' => $rootNode,
        'nodes' => array_values($nodes),
        'relationships' => array_values($relationships),
    ]);
}


    private function formatNode($node)
    {
        return [
            'id' => $node->getId(),
            'labels' => $node->getLabels(),
            'properties' => $node->getProperties()
        ];
    }

    private function formatRelationship($rel)
    {
        return [
            'id' => $rel->getId(),
            'type' => $rel->getType(),
            'startNode' => $rel->getStartNodeId(),
            'endNode' => $rel->getEndNodeId(),
            'properties' => $rel->getProperties()
        ];
    }
}
