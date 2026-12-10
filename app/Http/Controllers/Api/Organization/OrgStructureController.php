<?php

namespace App\Http\Controllers\Api\Organization;

use App\Http\Controllers\Api\Concerns\ResolvesApiIdentity;
use App\Http\Controllers\Controller;
use App\Services\Group\GroupAccess;
use App\Services\Org\OrgStructureService;
use App\Support\PersonalAccessTokenResolver;
use Illuminate\Http\Request;

/**
 * GET /api/organization/structure - the Organization -> institutes -> centers -> departments tree with head counts (docs/organization-structure/PLAN.md).
 *
 * The institute comes from the token. Whether the caller may also see the other branches of their group is decided by GroupAccess::resolve() on the token's
 * owner, exactly as the group endpoints do; nothing in the request can widen it.
 */
class OrgStructureController extends Controller
{
    use ResolvesApiIdentity;

    public function __construct(private readonly OrgStructureService $structure)
    {
    }

    public function index(Request $request)
    {
        $identity = $this->resolveApiIdentity($request);

        if (! is_array($identity)) {
            return $identity;
        }

        $token = trim((string) ($request->bearerToken() ?: $request->input('token')));
        $owner = PersonalAccessTokenResolver::findToken($token)?->tokenable;

        return response()->json([
            'status' => 1,
            'data' => $this->structure->build((int) $identity['sub_institute_id'], GroupAccess::resolve($owner)),
        ]);
    }

    public function employees(Request $request, int $department)
    {
        $identity = $this->resolveApiIdentity($request);

        if (! is_array($identity)) {
            return $identity;
        }

        $token = trim((string) ($request->bearerToken() ?: $request->input('token')));
        $owner = PersonalAccessTokenResolver::findToken($token)?->tokenable;
        $actor = GroupAccess::resolve($owner);

        return response()->json([
            'status' => 1,
            'data' => $this->structure->employees(
                (int) $identity['sub_institute_id'],
                $actor,
                $department,
            ),
        ]);
    }
}
