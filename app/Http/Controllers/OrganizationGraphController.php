<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Api\Concerns\ResolvesApiIdentity;
use App\Models\LmsDataContentNeo4j;
use App\Services\Neo4jService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class OrganizationGraphController extends Controller
{
    use ResolvesApiIdentity;

    protected $neo4jService;

    public function __construct(Neo4jService $neo4jService)
    {
        $this->neo4jService = $neo4jService;
    }

    /**
     * ── EXPLICIT TENANT CHECK, ADDED ─────────────────────────────────────────
     *
     * Previously this method had NO tenant check at all: any caller holding a
     * valid token for ANY organisation could pass any orgId and read that
     * organisation's entire department/job-role graph. Same gap as
     * JobRoleGraphController and DepartmentGraphController had; fixed the
     * same way.
     *
     * `school_setup` (the organisation root) carries no `sub_institute_id`
     * column of its own — per the documented graph model, an organisation
     * IS its own tenant (`sub_institute_id` on its node equals
     * `school_setup.id`). So the check is: the caller's own tenant id
     * (resolved via ResolvesApiIdentity, never a request parameter) must
     * equal the requested orgId, and that row must actually exist. A
     * cross-tenant or unresolved caller gets the same empty-graph shape
     * already returned for an unknown id.
     *
     * NOT using App\Http\Controllers\Concerns\VerifiesGraphTenantOwnership
     * here, deliberately: that trait checks "does a row's own tenant column
     * equal the caller's tenant", and `school_setup` has no tenant column of
     * its own to check - the identity comparison below (`$tenantId ===
     * $orgId`) already *is* the whole check. Routing it through a
     * table/column helper built for the other shape would not simplify
     * this, only disguise it.
     */
    public function show(Request $request, $orgId)
    {
        $tenantId = $this->apiTenantId($request);
        $orgId = (int) $orgId;

        $owned = $tenantId !== null && $tenantId === $orgId && DB::table('school_setup')
            ->where('id', $orgId)
            ->whereNull('deleted_at')
            ->exists();

        if (! $owned) {
            return response()->json(['rootNode' => null, 'nodes' => [], 'relationships' => []]);
        }

        $client = $this->neo4jService->getClient();

        $result = $client->run(
            'MATCH (o:Organization {orgId: $orgId})
            OPTIONAL MATCH (d:Department)-[r1:BELONGS_TO_ORG]->(o)
            OPTIONAL MATCH (d)-[r2:HAS_PARENT]->(parent:Department)
            OPTIONAL MATCH (j:JobRole)-[r3:IS_IN_DEPT]->(d)
            OPTIONAL MATCH (j)-[r4:BELONGS_TO_ORG]->(o)
            RETURN o, d, parent, j, r1, r2, r3, r4;',
            ['orgId' => is_numeric($orgId) ? (int)$orgId : $orgId]
        );

        $nodes = [];
        $relationships = [];
        $rootNode = null;

        foreach ($result as $record) {
            $o = $record->get('o');
            if (!$rootNode) {
                $rootNode = $this->formatNode($o);          
                $nodes[$rootNode['id']] = $rootNode;
            }

            if ($record->get('d')) {
                $node = $this->formatNode($record->get('d'));
                $nodes[$node['id']] = $node;
            }
            if ($record->get('parent')) {
                $node = $this->formatNode($record->get('parent'));
                $nodes[$node['id']] = $node;
            }

            if ($record->get('j')) {
                $node = $this->formatNode($record->get('j'));
                $nodes[$node['id']] = $node;
            }

            if ($record->get('r1')) {
                $relationships[] = $this->formatRelationship($record->get('r1'));
            }
            if ($record->get('r2')) {
                $relationships[] = $this->formatRelationship($record->get('r2'));
            }
            if ($record->get('r3')) {
                $relationships[] = $this->formatRelationship($record->get('r3'));
            }
            if ($record->get('r4')) {
                $relationships[] = $this->formatRelationship($record->get('r4'));
            }
        }

        return response()->json([
            'rootNode' => $rootNode,
            'nodes' => array_values($nodes),
            'relationships' => $relationships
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

