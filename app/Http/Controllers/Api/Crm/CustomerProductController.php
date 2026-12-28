<?php

namespace App\Http\Controllers\Api\Crm;

use App\Domain\CustomerPortal\CustomerProducts;
use App\Domain\CustomerPortal\CustomerView;
use App\Domain\CustomerPortal\Implementation;
use App\Http\Controllers\Api\Concerns\ResolvesApiIdentity;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * The products organisations have, and how their implementation is going (docs/customer-portal/CONTRACT.md section 4.1, routes/customer_products.php).
 * The tenant comes from the token, never from the request; another organisation's record answers 404.
 */
class CustomerProductController extends Controller
{
    use ResolvesApiIdentity;

    public function index(Request $request): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);
        if (! is_array($identity)) {
            return $identity;
        }

        return $this->ok('Customer products.', CustomerProducts::paginate($identity['sub_institute_id'], [
            'organizationId' => (int) $request->input('organizationId'),
            'productId' => (int) $request->input('productId'),
            'status' => (string) $request->input('status'),
            'search' => (string) $request->input('search'),
            'page' => (int) $request->input('page', 1),
            'perPage' => (int) $request->input('per_page', 20),
        ]));
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);

        return is_array($identity) ? $this->detail($identity['sub_institute_id'], $id, 'Customer product.') : $identity;
    }

    public function store(Request $request): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);
        if (! is_array($identity)) {
            return $identity;
        }
        $validator = Validator::make($request->all(), [
            'organizationId' => 'required|integer',
            'productId' => 'required|integer',
            'purchasedOn' => 'nullable|date_format:Y-m-d',
            'ownerId' => 'nullable|integer',
        ]);
        if ($validator->fails()) {
            return $this->fail($validator->errors()->first(), 422);
        }

        $result = CustomerProducts::create($identity['sub_institute_id'], $identity['user_id'], $validator->validated());

        return $result['ok'] ? $this->detail($identity['sub_institute_id'], $result['id'], $result['message'], 201) : $this->fail($result['message'], $result['code']);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);
        if (! is_array($identity)) {
            return $identity;
        }
        $validator = Validator::make($request->all(), [
            'status' => ['nullable', Rule::in(array_keys(CustomerProducts::STATUS_LABELS))],
            'ownerId' => 'nullable|integer',
            'targetDate' => 'nullable|date_format:Y-m-d',
            'delayReason' => 'nullable|string|max:500',
            'notes' => 'nullable|string|max:5000',
            'portalVisible' => 'nullable|boolean',
        ]);
        if ($validator->fails()) {
            return $this->fail($validator->errors()->first(), 422);
        }

        // Only what the request names is touched.
        $data = $request->only(['status', 'ownerId', 'targetDate', 'delayReason', 'notes', 'portalVisible']);
        $result = CustomerProducts::update($identity['sub_institute_id'], $identity['user_id'], $id, $data);

        return $result['ok'] ? $this->detail($identity['sub_institute_id'], $id, $result['message']) : $this->fail($result['message'], $result['code']);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);
        if (! is_array($identity)) {
            return $identity;
        }

        return CustomerProducts::delete($identity['sub_institute_id'], $identity['user_id'], $id)
            ? $this->ok('Removed.')
            : $this->fail('Customer product not found.', 404);
    }

    public function start(Request $request, int $id): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);
        if (! is_array($identity)) {
            return $identity;
        }
        $validator = Validator::make($request->all(), [
            'startDate' => 'required|date_format:Y-m-d',
            'durationDays' => 'nullable|integer|between:1,730',
            'ownerId' => 'required|integer',
            'steps' => 'nullable|array|max:50',
            'steps.*.title' => 'required|string|max:191',
            'steps.*.customerLabel' => 'nullable|string|max:191',
            'steps.*.customerVisible' => 'nullable|boolean',
            'steps.*.needsCustomer' => 'nullable|boolean',
            'steps.*.offsetDays' => 'nullable|integer|between:0,730',
            'syear' => 'nullable|max:10',
        ]);
        if ($validator->fails()) {
            return $this->fail($validator->errors()->first(), 422);
        }

        $result = Implementation::start($identity['sub_institute_id'], $identity['user_id'], $id, [
            'startDate' => $request->input('startDate'),
            'durationDays' => $request->input('durationDays'),
            'ownerId' => (int) $request->input('ownerId'),
            'steps' => $request->input('steps'),
            'syear' => $request->input('syear'),
        ]);

        return $result['ok'] ? $this->detail($identity['sub_institute_id'], $id, $result['message'], 201) : $this->fail($result['message'], $result['code']);
    }

    /** "View as customer": the same code the portal runs. */
    public function customerView(Request $request, int $id): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);
        if (! is_array($identity)) {
            return $identity;
        }
        $record = CustomerProducts::find($identity['sub_institute_id'], $id);
        if ($record === null) {
            return $this->fail('Customer product not found.', 404);
        }
        $view = CustomerView::product($identity['sub_institute_id'], (int) $record->organization_id, $id);

        return $view === null ? $this->fail('The customer does not see this product.', 404) : $this->ok('What the customer sees.', $view);
    }

    public function unlistedTasks(Request $request, int $id): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);
        if (! is_array($identity)) {
            return $identity;
        }
        $record = CustomerProducts::find($identity['sub_institute_id'], $id);

        return $record === null
            ? $this->fail('Customer product not found.', 404)
            : $this->ok('Project tasks not in the list.', Implementation::unlistedTasks($identity['sub_institute_id'], $record));
    }

    private function detail(int $tenant, int $id, string $message, int $code = 200): JsonResponse
    {
        $detail = CustomerProducts::detail($tenant, $id);

        return $detail === null ? $this->fail('Customer product not found.', 404) : $this->ok($message, $detail, $code);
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
