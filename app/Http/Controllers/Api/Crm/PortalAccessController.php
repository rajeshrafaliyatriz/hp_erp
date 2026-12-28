<?php

namespace App\Http\Controllers\Api\Crm;

use App\Domain\CustomerPortal\PortalAccess;
use App\Http\Controllers\Api\Concerns\ResolvesApiIdentity;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/** Staff: who of an organisation's contacts may use the Customer Portal (docs/customer-portal/CONTRACT.md section 4.3). The routes add the rights check. */
class PortalAccessController extends Controller
{
    use ResolvesApiIdentity;

    public function index(Request $request, int $orgId): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);
        if (! is_array($identity)) {
            return $identity;
        }

        return $this->isOrganisation($identity['sub_institute_id'], $orgId)
            ? $this->ok('Portal access.', PortalAccess::overview($identity['sub_institute_id'], $orgId))
            : $this->fail('Organization not found.', 404);
    }

    public function invite(Request $request, int $contactId): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);
        if (! is_array($identity)) {
            return $identity;
        }
        if (($problem = $this->badSend($request)) !== null) {
            return $this->fail($problem, 422);
        }
        $contact = $this->contact($identity['sub_institute_id'], $contactId);
        if ($contact === null) {
            return $this->fail('Contact not found.', 404);
        }

        $result = PortalAccess::invite($identity['sub_institute_id'], $contact, $request->input('send') === 'email', $identity['user_id']);

        return $result['ok'] ? $this->ok($result['message'], $result['data']) : $this->fail($result['message'], 422);
    }

    public function inviteAll(Request $request, int $orgId): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);
        if (! is_array($identity)) {
            return $identity;
        }
        if (($problem = $this->badSend($request)) !== null) {
            return $this->fail($problem, 422);
        }
        if (! $this->isOrganisation($identity['sub_institute_id'], $orgId)) {
            return $this->fail('Organization not found.', 404);
        }

        $results = PortalAccess::inviteAll($identity['sub_institute_id'], $orgId, $request->input('send') === 'email', $identity['user_id']);

        return $this->ok('Invitations made.', ['results' => $results]);
    }

    public function update(Request $request, int $contactId): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);
        if (! is_array($identity)) {
            return $identity;
        }

        $validator = Validator::make($request->all(), ['permBilling' => 'sometimes|required|boolean', 'permTickets' => 'sometimes|required|boolean']);
        if ($validator->fails()) {
            return $this->fail($validator->errors()->first(), 422);
        }

        $changes = [];
        foreach (['permBilling' => 'perm_billing', 'permTickets' => 'perm_tickets'] as $field => $column) {
            if ($request->has($field)) {
                $changes[$column] = $request->boolean($field) ? 1 : 0;
            }
        }
        if ($changes === []) {
            return $this->fail('Say which permission to change: permBilling or permTickets.', 422);
        }

        $contact = $this->contact($identity['sub_institute_id'], $contactId);
        $account = $contact === null ? null : PortalAccess::permissions($identity['sub_institute_id'], $contact, $changes);

        return $account === null ? $this->fail('This contact has no portal access.', 404) : $this->ok('Portal permissions saved.', $account);
    }

    public function destroy(Request $request, int $contactId): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);
        if (! is_array($identity)) {
            return $identity;
        }

        return PortalAccess::revoke($identity['sub_institute_id'], $contactId)
            ? $this->ok('Portal access removed. They are signed out.')
            : $this->fail('This contact has no portal access.', 404);
    }

    private function badSend(Request $request): ?string
    {
        $validator = Validator::make($request->all(), ['send' => 'required|in:link,email']);

        return $validator->fails() ? $validator->errors()->first() : null;
    }

    private function contact(int $tenant, int $contactId): ?object
    {
        return DB::table('crm_contacts')->where('sub_institute_id', $tenant)->where('id', $contactId)->whereNull('deleted_at')->first();
    }

    private function isOrganisation(int $tenant, int $organizationId): bool
    {
        return DB::table('crm_organizations')->where('sub_institute_id', $tenant)->where('id', $organizationId)->whereNull('deleted_at')->exists();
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
