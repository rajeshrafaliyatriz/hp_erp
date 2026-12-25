<?php

namespace App\Http\Controllers\Api\Crm;

use App\Domain\CustomerPortal\CustomerUpdates;
use App\Http\Controllers\Api\Concerns\ResolvesApiIdentity;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * Updates a team writes to a customer organisation (docs/customer-portal/CONTRACT.md section 4.1). Nothing is sent: a published update is read in the portal.
 */
class CustomerUpdateController extends Controller
{
    use ResolvesApiIdentity;

    public function index(Request $request, int $orgId): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);
        if (! is_array($identity)) {
            return $identity;
        }

        return $this->isOrganisation($identity['sub_institute_id'], $orgId)
            ? $this->ok('Customer updates.', CustomerUpdates::forOrganization($identity['sub_institute_id'], $orgId))
            : $this->fail('Organization not found.', 404);
    }

    public function store(Request $request, int $orgId): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);
        if (! is_array($identity)) {
            return $identity;
        }
        if (! $this->isOrganisation($identity['sub_institute_id'], $orgId)) {
            return $this->fail('Organization not found.', 404);
        }
        $validator = Validator::make($request->all(), [
            'title' => 'required|string|max:191',
            'body' => 'required|string|max:5000',
            'publish' => 'nullable|boolean',
            'customerProductId' => 'nullable|integer',
        ]);
        if ($validator->fails()) {
            return $this->fail($validator->errors()->first(), 422);
        }

        $result = CustomerUpdates::create($identity['sub_institute_id'], $identity['user_id'], $orgId, $validator->validated());

        return $result['ok']
            ? $this->ok($result['message'], CustomerUpdates::one($identity['sub_institute_id'], $result['id']), 201)
            : $this->fail($result['message'], $result['code']);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);
        if (! is_array($identity)) {
            return $identity;
        }
        $validator = Validator::make($request->all(), [
            'title' => 'sometimes|required|string|max:191',
            'body' => 'sometimes|required|string|max:5000',
            'publish' => 'nullable|boolean',
        ]);
        if ($validator->fails()) {
            return $this->fail($validator->errors()->first(), 422);
        }

        return CustomerUpdates::change($identity['sub_institute_id'], $id, $request->only(['title', 'body', 'publish']))
            ? $this->ok('Saved.', CustomerUpdates::one($identity['sub_institute_id'], $id))
            : $this->fail('Update not found.', 404);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);
        if (! is_array($identity)) {
            return $identity;
        }
        $update = CustomerUpdates::one($identity['sub_institute_id'], $id);

        return $update !== null && CustomerUpdates::remove($identity['sub_institute_id'], $id)
            ? $this->ok('Removed.', $update)
            : $this->fail('Update not found.', 404);
    }

    private function isOrganisation(int $tenant, int $organisationId): bool
    {
        return DB::table('crm_organizations')->where('sub_institute_id', $tenant)->where('id', $organisationId)->whereNull('deleted_at')->exists();
    }

    private function ok(string $message, mixed $data = null, int $code = 200): JsonResponse
    {
        return response()->json(['status' => 1, 'message' => $message, 'data' => $data], $code);
    }

    private function fail(string $message, int $code): JsonResponse
    {
        return response()->json(['status' => 0, 'message' => $message], $code);
    }
}
