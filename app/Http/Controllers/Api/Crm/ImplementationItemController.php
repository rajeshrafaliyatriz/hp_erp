<?php

namespace App\Http\Controllers\Api\Crm;

use App\Domain\CustomerPortal\CustomerProducts;
use App\Domain\CustomerPortal\Implementation;
use App\Http\Controllers\Api\Concerns\ResolvesApiIdentity;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * The steps of an implementation and the plan a product follows (docs/customer-portal/CONTRACT.md section 4.1, routes/customer_products.php).
 * Every change of an item answers with the whole customer product, so the screen redraws its progress from one place.
 */
class ImplementationItemController extends Controller
{
    use ResolvesApiIdentity;

    public function store(Request $request, int $id): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);
        if (! is_array($identity)) {
            return $identity;
        }
        $record = CustomerProducts::find($identity['sub_institute_id'], $id);
        if ($record === null) {
            return $this->fail('Customer product not found.', 404);
        }
        $validator = Validator::make($request->all(), [
            'title' => 'required|string|max:191',
            'customerLabel' => 'nullable|string|max:191',
            'customerNote' => 'nullable|string|max:1000',
            'customerVisible' => 'nullable|boolean',
            'needsCustomer' => 'nullable|boolean',
            'dueDate' => 'nullable|date_format:Y-m-d',
            'taskId' => 'nullable|integer',
            'createTask' => 'nullable|array',
            'createTask.assigneeId' => 'required_with:createTask|integer',
            'createTask.dueDate' => 'required_with:createTask|date_format:Y-m-d',
        ]);
        if ($validator->fails()) {
            return $this->fail($validator->errors()->first(), 422);
        }

        $result = Implementation::addItem($identity['sub_institute_id'], $identity['user_id'], $record,
            $request->only(['title', 'customerLabel', 'customerNote', 'customerVisible', 'needsCustomer', 'dueDate', 'taskId', 'createTask']));

        return $result['ok'] ? $this->detail($identity['sub_institute_id'], $id, $result['message'], 201) : $this->fail($result['message'], $result['code']);
    }

    public function update(Request $request, int $itemId): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);
        if (! is_array($identity)) {
            return $identity;
        }
        $item = Implementation::findItem($identity['sub_institute_id'], $itemId);
        if ($item === null) {
            return $this->fail('Item not found.', 404);
        }
        $validator = Validator::make($request->all(), [
            'title' => 'sometimes|required|string|max:191',
            'customerLabel' => 'nullable|string|max:191',
            'customerNote' => 'nullable|string|max:1000',
            'customerVisible' => 'sometimes|boolean',
            'needsCustomer' => 'sometimes|boolean',
            'state' => ['nullable', Rule::in(Implementation::ITEM_STATES)],
            'dueDate' => 'nullable|date_format:Y-m-d',
            'sortOrder' => 'nullable|integer|min:0|max:100000',
        ]);
        if ($validator->fails()) {
            return $this->fail($validator->errors()->first(), 422);
        }

        $result = Implementation::updateItem($identity['sub_institute_id'], $identity['user_id'], $item,
            $request->only(['title', 'customerLabel', 'customerNote', 'customerVisible', 'needsCustomer', 'state', 'dueDate', 'sortOrder']));

        return $result['ok']
            ? $this->detail($identity['sub_institute_id'], (int) $item->customer_product_id, $result['message'])
            : $this->fail($result['message'], $result['code']);
    }

    public function destroy(Request $request, int $itemId): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);
        if (! is_array($identity)) {
            return $identity;
        }
        $item = Implementation::findItem($identity['sub_institute_id'], $itemId);
        if ($item === null) {
            return $this->fail('Item not found.', 404);
        }
        Implementation::removeItem($identity['sub_institute_id'], $identity['user_id'], $item);

        return $this->detail($identity['sub_institute_id'], (int) $item->customer_product_id, 'Removed.');
    }

    public function steps(Request $request, int $productId): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);
        if (! is_array($identity)) {
            return $identity;
        }

        return $this->isProduct($identity['sub_institute_id'], $productId)
            ? $this->ok('Implementation steps.', Implementation::plan($identity['sub_institute_id'], $productId))
            : $this->fail('Product not found.', 404);
    }

    public function saveSteps(Request $request, int $productId): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);
        if (! is_array($identity)) {
            return $identity;
        }
        if (! $this->isProduct($identity['sub_institute_id'], $productId)) {
            return $this->fail('Product not found.', 404);
        }
        $validator = Validator::make($request->all(), [
            'steps' => 'present|array|max:50',
            'steps.*.title' => 'required|string|max:191',
            'steps.*.customerLabel' => 'nullable|string|max:191',
            'steps.*.customerVisible' => 'nullable|boolean',
            'steps.*.needsCustomer' => 'nullable|boolean',
            'steps.*.offsetDays' => 'nullable|integer|between:0,730',
        ]);
        if ($validator->fails()) {
            return $this->fail($validator->errors()->first(), 422);
        }

        Implementation::savePlan($identity['sub_institute_id'], $identity['user_id'], $productId, (array) $request->input('steps'));

        return $this->ok('Implementation steps saved.', Implementation::plan($identity['sub_institute_id'], $productId));
    }

    private function isProduct(int $tenant, int $productId): bool
    {
        return DB::table('g2g_product_master')->where('sub_institute_id', $tenant)->where('id', $productId)->exists();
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
