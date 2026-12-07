<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Api\Concerns\ResolvesApiIdentity;
use App\Models\LmsDataContentNeo4j;
use App\Services\Neo4jService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class DepartmentGraphController extends Controller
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
     * valid token for ANY organisation could pass any deptId and read that
     * department's graph (and its parent/child/job-role neighbourhood) — the
     * route's `api.token` middleware only proves the token is valid, not that
     * the token owner's organisation owns this department. Same gap as
     * JobRoleGraphController had before its own hardening pass; fixed the
     * same way here.
     *
     * `hrms_departments` carries `sub_institute_id` directly, so the id is
     * checked against the caller's own tenant (resolved via
     * ResolvesApiIdentity, never a request parameter) before any Cypher
     * runs. A cross-tenant or unresolved caller gets the same empty-graph
     * shape already returned for an unknown id, so this check cannot be used
     * to probe whether an id exists in another organisation.
     */
    public function show(Request $request, $deptId)
    {
        $tenantId = $this->apiTenantId($request);
        $deptId = (int) $deptId;

        $owned = $tenantId !== null && DB::table('hrms_departments')
            ->where('id', $deptId)
            ->where('sub_institute_id', $tenantId)
            ->whereNull('deleted_at')
            ->exists();

        if (! $owned) {
            return response()->json(['rootNode' => null, 'nodes' => [], 'relationships' => []]);
        }

        $client = $this->neo4jService->getClient();

        $result = $client->run(
            'MATCH (d:Department {deptId: $deptId})
            OPTIONAL MATCH (d)-[r1:BELONGS_TO_ORG]->(o:Organization)
            OPTIONAL MATCH (d)-[r2:HAS_BELONGS_TO_ORGPARENT]->(parent:Department)
            OPTIONAL MATCH (child:Department)-[r3:HAS_PARENT]->(d)
            OPTIONAL MATCH (j:JobRole)-[r4:IS_IN_DEPT]->(d)
            RETURN d, o, parent, child, j, r1, r2, r3, r4;',
            ['deptId' => is_numeric($deptId) ? (int)$deptId : $deptId]
        );

        $nodes = [];
        $relationships = [];
        $rootNode = null;

        foreach ($result as $record) {
            $o = $record->get('d');
            if (!$rootNode) {
                $rootNode = $this->formatNode($o);          
                $nodes[$rootNode['id']] = $rootNode;
            }

            if ($record->get('o')) {
                $node = $this->formatNode($record->get('o'));
                $nodes[$node['id']] = $node;
            }
            if ($record->get('parent')) {
                $node = $this->formatNode($record->get('parent'));
                $nodes[$node['id']] = $node;
            }

            if ($record->get('child')) {
                $node = $this->formatNode($record->get('child'));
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
